<?php

declare(strict_types=1);

namespace App\Domain\Privacy\Erasure;

use App\Domain\Audit\Holds\HoldMatcher;
use App\Domain\Audit\Holds\HoldService;
use App\Jobs\Inbox\IndexSearchDocuments;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Tenancy\PlatformActor;
use App\Support\Tenancy\PlatformConnection;
use App\Support\Tenancy\RunsWithinTenant;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Carries out an approved erasure, stage by stage (Doc 17 FR-15, T-05, FS-03).
 *
 * There is no way back in it: what is erased stays erased, so a stage that fails is tried again
 * from where the rows say, and after five tries a person is told. A stage is finished when a new
 * count finds nothing, never because the work was done; the last stage counts everything again.
 *
 * Deleting needs the platform's connection, because the application's own role may not delete.
 * Every statement on it names the company (ErasureScope).
 *
 * @phpstan-import-type Plan from ErasureScope
 *
 * @phpstan-type Run object{id: string, customer_id: string, reference: string, source: string, scope: string, conversation_ids: string|null, merged_scope: string|null, retained: string|null, status: string, hold_decision: string|null}
 * @phpstan-type Stage object{id: string, stage: string, status: string, erased: int, attempts: int, before_counts: string|null}
 */
final class ErasureRunner
{
    use RunsWithinTenant;

    private const TRIES = 5;

    /** Seconds before the next try. */
    private const WAITS = [10, 30, 60, 120];

    private const ROWS = 500;

    /** 'eras' */
    private const LOCKS = 0x65726173;

    public function __construct(
        private readonly ErasureHooks $hooks,
        private readonly ErasurePlanner $planner,
        private readonly ErasureReport $report,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Works for about this many seconds. The queue hands a job out a second time after 90, so a
     * long erasure is many short jobs.
     *
     * @return int|null seconds until it should be called again; null when there is nothing more to do
     */
    public function advance(string $tenantId, string $requestId, float $seconds): ?int
    {
        $free = $this->platform(static fn (): bool => DB::connection(PlatformConnection::NAME)->scalar('SELECT pg_try_advisory_lock(?, hashtext(?))', [self::LOCKS, $requestId]) === true);
        if (! $free) {
            return null; // another worker is at it
        }
        try {
            return $this->work($tenantId, $requestId, microtime(true) + $seconds);
        } finally {
            $this->platform(static fn (): mixed => DB::connection(PlatformConnection::NAME)->scalar('SELECT pg_advisory_unlock(?, hashtext(?))', [self::LOCKS, $requestId]));
        }
    }

    private function work(string $tenantId, string $requestId, float $until): ?int
    {
        /** @var Run|null $run */
        $run = $this->withinTenant($tenantId, fn (): ?object => $this->begin($tenantId, $requestId));
        if ($run === null) {
            return null;
        }
        // What has come since the last slice belongs to it: a chat that began a moment ago, for one.
        [$plan, $obstacle] = $this->withinTenant($tenantId, fn (): array => $this->current($run));
        $hooks = $this->hooks->all();
        /** @var list<Stage> $stages */
        $stages = $this->withinTenant($tenantId, static fn (): array => DB::table('erasure_stages')->where('erasure_request_id', $requestId)->orderBy('position')->get(['id', 'stage', 'status', 'erased', 'attempts', 'before_counts'])->all());
        foreach ($stages as $stage) {
            if ($stage->status === 'done') {
                continue;
            }
            try {
                if ($obstacle !== null) {
                    throw new ErasureStopped($obstacle);
                }
                $finished = $stage->stage === ErasureHooks::VERIFICATION
                    ? $this->verify($tenantId, $run, $stage, $plan, $hooks, $until)
                    : $this->stage($tenantId, $run, $stage, $plan, $hooks[$stage->stage], $until);
                if (! $finished) {
                    return 0;
                }
            } catch (Throwable $e) {
                return $this->failed($tenantId, $run, $stage, $e);
            }
        }
        /** @var Plan $plan the last count may have brought it up to date */
        $plan = json_decode($this->withinTenant($tenantId, fn (): string => $this->plan($run->id)), true);
        $this->withinTenant($tenantId, fn () => $this->finish($tenantId, $run, $plan));

        return null;
    }

    /**
     * The plan as it is now, and what a person has to settle before it can go on: a hold that was
     * made after the approval (EC-03, EC-05), or a ticket that was opened after it (FR-16).
     *
     * @param  Run  $run
     * @return array{0: Plan, 1: string|null}
     */
    private function current(object $run): array
    {
        /** @var Plan $before */
        $before = json_decode($this->plan($run->id), true);
        $plan = $this->planner->refresh($run, $before);
        if (ErasurePlanner::undecided($this->planner->holds($plan), $run->hold_decision) !== []) {
            return [$before, ErasureStopped::HOLD];
        }
        ksort($plan);
        ksort($before);
        if ($plan !== $before) {
            DB::table('erasure_requests')->where('id', $run->id)->update(['plan' => self::json($plan)]);
        }

        return [$plan, $this->planner->openTickets($plan) === [] ? null : ErasureStopped::TICKET];
    }

    private function plan(string $requestId): string
    {
        $plan = DB::table('erasure_requests')->where('id', $requestId)->value('plan');

        return is_string($plan) ? $plan : throw new RuntimeException('an approved erasure has a plan.');
    }

    /** @return Run|null */
    private function begin(string $tenantId, string $requestId): ?object
    {
        return DB::transaction(function () use ($tenantId, $requestId): ?object {
            /** @var Run|null $run */
            $run = DB::table('erasure_requests')->where('id', $requestId)->whereIn('status', ['approved', 'running'])->lockForUpdate()->first(['id', 'customer_id', 'reference', 'source', 'scope', 'conversation_ids', 'merged_scope', 'retained', 'status', 'hold_decision']);
            if ($run !== null && $run->status === 'approved') {
                foreach ([...array_keys($this->hooks->all()), ErasureHooks::VERIFICATION] as $position => $stage) {
                    DB::table('erasure_stages')->insertOrIgnore(['id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'erasure_request_id' => $requestId, 'stage' => $stage, 'position' => $position]);
                }
                DB::table('erasure_requests')->where('id', $requestId)->update(['status' => 'running', 'started_at' => DB::raw('now()'), 'progress_at' => DB::raw('now()')]);
            }

            return $run;
        });
    }

    /**
     * @param  Run  $run
     * @param  Stage  $stage
     * @param  Plan  $plan
     */
    private function stage(string $tenantId, object $run, object $stage, array $plan, ErasureHook $hook, float $until): bool
    {
        if ($stage->before_counts === null) {
            $before = $this->through($tenantId, $plan, $hook, $hook->count(...));
            $flags = $hook->stage() === 'profile' && $plan['full'] ? $this->rgHistory($tenantId, $plan) : 0;
            $this->withinTenant($tenantId, fn () => DB::transaction(function () use ($stage, $before, $flags, $run): void {
                DB::table('erasure_stages')->where('id', $stage->id)->update(['status' => 'running', 'before_counts' => self::json($before), 'started_at' => DB::raw('now()')]);
                if ($flags > 0) {
                    // Its own entry, which only holders of customers.rg_flag.view can see (FR-16).
                    $this->audit->record('erasure.rg_history_erased', 'customer', $run->customer_id, AuditActor::System, ['reference' => $run->reference, 'entries' => $flags]);
                }
            }));
        }
        if (! $this->empty($tenantId, $plan, $hook, $stage, $run, $until)) {
            return false;
        }
        $after = $this->through($tenantId, $plan, $hook, $hook->count(...));
        if (array_sum($after) > 0) {
            throw new RuntimeException('something is left after the stage: '.self::json(array_filter($after)));
        }
        $this->withinTenant($tenantId, fn () => $this->done($run, $stage, $after));

        return true;
    }

    /**
     * Everything is counted again. A message that was on its way when the first stage ran can have
     * arrived since; it goes now.
     *
     * @param  Run  $run
     * @param  Stage  $stage
     * @param  Plan  $plan
     * @param  array<string, ErasureHook>  $hooks
     */
    private function verify(string $tenantId, object $run, object $stage, array $plan, array $hooks, float $until): bool
    {
        // The profile is a tombstone by now, so no chat can join it any more. The last look for one.
        [$plan] = $this->withinTenant($tenantId, fn (): array => $this->current($run));
        $left = [];
        foreach ($hooks as $hook) {
            if (array_sum($this->through($tenantId, $plan, $hook, $hook->count(...))) === 0) {
                continue;
            }
            if (! $this->empty($tenantId, $plan, $hook, $stage, $run, $until)) {
                return false;
            }
            $left += array_filter($this->through($tenantId, $plan, $hook, $hook->count(...)));
        }
        if ($left !== []) {
            throw new RuntimeException('the last count found something: '.self::json($left));
        }
        $this->withinTenant($tenantId, fn () => $this->done($run, $stage, []));

        return true;
    }

    /**
     * @param  Plan  $plan
     * @param  Stage  $stage
     * @param  Run  $run
     */
    private function empty(string $tenantId, array $plan, ErasureHook $hook, object $stage, object $run, float $until): bool
    {
        do {
            $erased = $this->through($tenantId, $plan, $hook, static fn (ErasureScope $scope): int => $hook->erase($scope, self::ROWS));
            $this->withinTenant($tenantId, static function () use ($stage, $erased, $run): void {
                DB::table('erasure_stages')->where('id', $stage->id)->increment('erased', $erased);
                DB::table('erasure_requests')->where('id', $run->id)->update(['progress_at' => DB::raw('now()')]);
            });
            if ($erased > 0 && microtime(true) >= $until) {
                return false;
            }
        } while ($erased > 0);

        return true;
    }

    /**
     * @param  Run  $run
     * @param  Stage  $stage
     * @param  array<string, int>  $after
     */
    private function done(object $run, object $stage, array $after): void
    {
        DB::transaction(function () use ($run, $stage, $after): void {
            DB::table('erasure_stages')->where('id', $stage->id)->update(['status' => 'done', 'after_counts' => self::json($after), 'finished_at' => DB::raw('now()'), 'error_reference' => null]);
            $erased = DB::table('erasure_stages')->where('id', $stage->id)->value('erased');
            $this->audit->record('erasure.stage_completed', 'erasure_request', $run->id, AuditActor::System, ['reference' => $run->reference, 'stage' => $stage->stage, 'erased' => $erased]);
        });
    }

    /**
     * @param  Run  $run
     * @param  Stage  $stage
     */
    private function failed(string $tenantId, object $run, object $stage, Throwable $e): ?int
    {
        $reference = $e instanceof ErasureStopped ? $e->why : 'E-'.strtoupper(Str::random(8));
        $again = ! $e instanceof ErasureStopped && $stage->attempts + 1 < self::TRIES;
        Log::error('an erasure stage failed', ['metric' => 'privacy.erasure_stage_failed', 'request_id' => $run->id, 'stage' => $stage->stage, 'attempt' => $stage->attempts + 1, 'reference' => $reference, 'exception' => $e::class, 'error' => $e->getMessage()]);

        $this->withinTenant($tenantId, fn () => DB::transaction(function () use ($run, $stage, $reference, $again): void {
            DB::table('erasure_stages')->where('id', $stage->id)->update(['attempts' => $stage->attempts + 1, 'status' => $again ? 'running' : 'failed', 'error_reference' => $reference]);
            if (! $again) {
                DB::table('erasure_requests')->where('id', $run->id)->update(['status' => 'failed', 'progress_at' => DB::raw('now()')]);
                $this->audit->record('erasure.stage_failed', 'erasure_request', $run->id, AuditActor::System, ['reference' => $run->reference, 'stage' => $stage->stage, 'error_reference' => $reference]);
            }
        }));

        return $again ? self::WAITS[min($stage->attempts, count(self::WAITS) - 1)] : null;
    }

    /**
     * @param  Run  $run
     * @param  Plan  $plan
     */
    private function finish(string $tenantId, object $run, array $plan): void
    {
        DB::transaction(function () use ($run, $plan): void {
            $total = DB::table('erasure_stages')->where('erasure_request_id', $run->id)->sum('erased');
            $this->audit->record('erasure.executed', 'erasure_request', $run->id, AuditActor::System, ['reference' => $run->reference, 'erased' => (int) $total, 'customer_id' => $run->customer_id]);
            $report = $this->report->assemble($run->id, $plan);
            $this->audit->record('erasure.verified', 'erasure_request', $run->id, AuditActor::System, [
                'reference' => $run->reference, 'residuals' => array_column($report['kept'], 'count', 'key'), 'backups_expired_by' => $report['backups_expired_by'], 'customer_id' => $run->customer_id,
            ]);
            // The addresses that the run searched by are the last of the person's data here.
            unset($plan['phones'], $plan['chats']);
            DB::table('erasure_requests')->where('id', $run->id)->update(['status' => 'completed', 'completed_at' => $report['completed_at'], 'report' => json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'plan' => self::json($plan)]);
            if ($plan['held'] === [] && $plan['full']) {
                DB::table('erasure_requests')->whereIn('customer_id', $plan['customers'])->whereNotNull('hold_decision')->update(['hold_decision' => DB::raw("hold_decision - 'addresses'")]);
            }
        });
        // The empty ticket can be found by its number again.
        /** @var list<object{id: string}> $tickets */
        $tickets = DB::select("SELECT t.id FROM tickets t WHERE {$this->planner->scope($plan)->tickets('t.id')}");
        foreach ($tickets as $ticket) {
            IndexSearchDocuments::dispatch($tenantId, $ticket->id);
        }
    }

    /** @param Plan $plan */
    private function rgHistory(string $tenantId, array $plan): int
    {
        return $this->withinTenant($tenantId, static fn (): int => DB::table('rg_flag_history')->whereIn('customer_id', $plan['customers'])->count() + DB::table('customers')->whereIn('id', $plan['customers'])->where('rg_flag', true)->count());
    }

    /**
     * Runs a hook where it belongs: on the platform's connection, or as the company.
     *
     * @template T
     *
     * @param  Plan  $plan
     * @param  Closure(ErasureScope): T  $work
     * @return T
     */
    private function through(string $tenantId, array $plan, ErasureHook $hook, Closure $work): mixed
    {
        if ($hook instanceof TenantSideHook) {
            $this->platform(fn () => DB::connection(PlatformConnection::NAME)->transaction(fn () => $this->assertNoHold($tenantId, $plan)));

            return $this->withinTenant($tenantId, static fn (): mixed => $work(new ErasureScope($tenantId, $plan, DB::connection())));
        }

        return $this->platform(fn (): mixed => DB::connection(PlatformConnection::NAME)->transaction(function () use ($tenantId, $plan, $work): mixed {
            $this->assertNoHold($tenantId, $plan);

            return $work(new ErasureScope($tenantId, $plan, DB::connection(PlatformConnection::NAME)));
        }));
    }

    /**
     * EC-03: asked in the same transaction as each deletion. A hold that is being made at this
     * moment waits for it (HoldService::create), and one that was made is seen.
     *
     * @param  Plan  $plan  what is under a hold that somebody has decided about is not in its conversations
     */
    private function assertNoHold(string $tenantId, array $plan): void
    {
        $db = DB::connection(PlatformConnection::NAME);
        $db->select('SELECT pg_advisory_xact_lock_shared(?, hashtext(?))', [HoldService::LOCKS, $tenantId]);
        $held = $db->scalar("SELECT EXISTS (SELECT 1 FROM audit_holds h WHERE h.tenant_id = ? AND h.released_at IS NULL AND (h.scope = 'tenant' OR (h.scope = 'object' AND h.object_type = 'customer' AND h.object_id = ANY(?::uuid[]))))
            OR EXISTS (SELECT 1 FROM conversations c WHERE c.tenant_id = ? AND c.id = ANY(?::uuid[]) AND ".HoldMatcher::conversation('c').')',
            [$tenantId, '{'.implode(',', $plan['customers']).'}', $tenantId, '{'.implode(',', $plan['conversations']).'}']);
        if ($held === true) {
            throw new ErasureStopped(ErasureStopped::HOLD);
        }
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function platform(Closure $work): mixed
    {
        return PlatformConnection::run(PlatformActor::ErasureJob, 'Doc 17 FR-15: carry out an approved erasure', $work);
    }

    /** @param array<string, mixed> $data */
    private static function json(array $data): string
    {
        return json_encode((object) $data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
