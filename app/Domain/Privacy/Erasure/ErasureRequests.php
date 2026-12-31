<?php

declare(strict_types=1);

namespace App\Domain\Privacy\Erasure;

use App\Domain\Audit\Masking\PayloadMasker;
use App\Jobs\Privacy\RunErasure;
use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The people's part of an erasure (Doc 17 FR-15): one person asks, another decides. There is no
 * setting for it, and the table refuses a row on which both are the same person (SEC-04).
 *
 * @phpstan-import-type Request from ErasurePlanner
 * @phpstan-import-type Plan from ErasureScope
 *
 * @phpstan-type Row object{id: string, customer_id: string, reference: string, source: string, scope: string, conversation_ids: string|null, merged_scope: string|null, notes: string, status: string, requested_by: string, requested_by_label: string, requested_at: string, review: string|null, retained: string|null, hold_decision: string|null, decided_by: string|null, decided_by_label: string|null, decided_at: string|null, decision_note: string|null, canceled_at: string|null, started_at: string|null, completed_at: string|null, report: string|null}
 */
final class ErasureRequests
{
    /** Only one of these per customer. */
    public const OPEN = ['requested', 'approved', 'running', 'failed'];

    /** The data is going or gone. */
    public const UNDER_WAY = ['approved', 'running', 'failed'];

    private const TIME = "to_char(%1\$s AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS %1\$s";

    public function __construct(private readonly TenantContext $context, private readonly AuditLogger $audit, private readonly ErasurePlanner $planner) {}

    /**
     * @param  array{source: string, scope: string, notes: string, conversations?: list<string>}  $input
     * @return array{id: string, reference: string}
     */
    public function create(User $by, string $customerId, array $input): array
    {
        return DB::transaction(function () use ($by, $customerId, $input): array {
            DB::table('customers')->where('id', $customerId)->lockForUpdate()->value('id');
            $open = DB::table('erasure_requests')->where('customer_id', $customerId)->whereIn('status', self::OPEN)->value('reference');
            if ($open !== null) {
                throw ErasureRefused::because('already_open', ['reference' => $open]);
            }
            $family = $this->planner->family($customerId);
            $full = $input['scope'] === 'full';
            $conversations = $full ? null : DB::table('conversations')->whereIn('customer_id', $family['members'])->whereIn('id', $input['conversations'] ?? [])->pluck('id')->all();
            if ($conversations === []) {
                throw ValidationException::withMessages(['conversations' => __('privacy.error.no_conversations')]);
            }
            $id = (string) Str::uuid7();
            $notes = PayloadMasker::text($input['notes']);
            // Doc 08 SEC-04 calls the reference by this entry; it stays the first one of the story.
            $entry = $this->audit->record('customer.erasure.initiated', 'customer', $customerId, AuditActor::Staff, ['reason' => $notes], actorId: $by->identifier());
            $reference = 'ERA-'.substr($entry, -8);
            DB::table('erasure_requests')->insert([
                'id' => $id, 'tenant_id' => $this->context->tenantId(), 'customer_id' => $customerId, 'reference' => $reference, 'source' => $input['source'], 'scope' => $input['scope'],
                'conversation_ids' => $conversations === null ? null : json_encode($conversations, JSON_THROW_ON_ERROR),
                // A profile that others were merged into cannot be told apart from them any more. A profile
                // that was merged away can: then a person says whether the whole person is meant (EC-04).
                'merged_scope' => $full && count($family['members']) > 1 && $family['survivor'] === $customerId ? 'whole_family' : null,
                'notes' => $notes, 'requested_by' => $by->identifier(), 'requested_by_label' => $by->name,
            ]);
            $this->record('erasure.requested', $id, $by, ['reference' => $reference, 'source' => $input['source'], 'scope' => $input['scope'], 'customer_id' => $customerId]);

            return ['id' => $id, 'reference' => $reference];
        });
    }

    /**
     * What the reviewers write down before anybody decides: which of the merged profiles, why
     * something stays, and what is done about a legal hold.
     *
     * @param  array{merged_scope?: string, retained?: array<string, string>, hold_decision?: string, hold_note?: string}  $input
     */
    public function review(User $by, string $id, array $input): void
    {
        DB::transaction(function () use ($by, $id, $input): void {
            $row = $this->locked($id, ['requested', 'failed']);
            $change = [];
            if ($row->status === 'requested' && isset($input['merged_scope']) && $row->scope === 'full') {
                $family = $this->planner->family($row->customer_id);
                if ($family['survivor'] !== $row->customer_id) {
                    $change['merged_scope'] = $input['merged_scope'];
                }
            }
            if ($row->status === 'requested' && isset($input['retained'])) {
                $known = array_intersect_key($input['retained'], ErasurePlanner::KEPT);
                /** @var array<string, string> $before */
                $before = $row->retained === null ? [] : json_decode($row->retained, true);
                $change['retained'] = json_encode((object) array_map(PayloadMasker::text(...), $known + $before), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            }
            if (isset($input['hold_decision'])) {
                if ($change !== []) {
                    DB::table('erasure_requests')->where('id', $id)->update($change); // the scope decides which holds are met
                }
                $plan = $this->planner->plan($this->find($id));
                $holds = $this->planner->holds($plan);
                if ($input['hold_decision'] === 'keep_held' && array_filter($holds, static fn (array $h): bool => $h['whole']) !== []) {
                    throw ErasureRefused::because('hold_whole');
                }
                $change['hold_decision'] = json_encode([
                    'decision' => $input['hold_decision'], 'note' => PayloadMasker::text($input['hold_note'] ?? ''), 'by' => $by->identifier(), 'by_label' => $by->name, 'at' => DB::scalar("SELECT to_char(now() AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"')"),
                    'holds' => array_map(static fn (array $h): array => ['id' => $h['id'], 'scope' => $h['scope'], 'object' => $h['object'], 'reason' => $h['reason']], $holds),
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            }
            if ($change === []) {
                throw ErasureRefused::because('nothing_to_change');
            }
            DB::table('erasure_requests')->where('id', $id)->update($change);
            $this->record('erasure.review_updated', $id, $by, ['reference' => $row->reference, 'changed' => array_keys($change)] + (isset($input['hold_decision']) ? ['decision' => $input['hold_decision'], 'reason' => $input['hold_note'] ?? ''] : []));
        });
    }

    /** @param  string  $seen  the digest of the review that this person had before them */
    public function approve(User $by, string $id, ?string $note, string $seen): void
    {
        DB::transaction(function () use ($by, $id, $note, $seen): void {
            $row = $this->locked($id, ['requested']);
            if ($row->requested_by === $by->identifier()) {
                throw ErasureRefused::because('own_request');
            }
            // A merge or an export of any of these profiles waits, or has happened and is seen.
            DB::table('customers')->whereIn('id', $this->planner->family($row->customer_id)['members'])->orderBy('id')->lockForUpdate()->pluck('id');
            $plan = $this->planner->plan($row);
            if (! hash_equals($this->planner->digest($row, $plan), $seen)) {
                throw ErasureRefused::because('changed_since');
            }
            if ($this->needsMergedScope($row)) {
                throw ErasureRefused::because('merged_scope_missing');
            }
            if ($this->planner->openTickets($plan) !== []) {
                throw ErasureRefused::because('open_tickets');
            }
            $holds = $this->planner->holds($plan);
            if (ErasurePlanner::undecided($holds, $row->hold_decision) !== []) {
                throw ErasureRefused::because(array_filter($holds, static fn (array $h): bool => $h['whole']) !== [] ? 'hold_whole' : 'hold_undecided');
            }
            $counts = $this->planner->counts($plan);
            DB::table('erasure_requests')->where('id', $id)->update([
                'status' => 'approved', 'decided_by' => $by->identifier(), 'decided_by_label' => $by->name, 'decided_at' => DB::raw('now()'), 'progress_at' => DB::raw('now()'),
                'decision_note' => $note === null ? null : PayloadMasker::text($note),
                'review' => json_encode(['counts' => $counts, 'kept' => $this->planner->kept($plan, $row->retained), 'profiles' => count($plan['customers']), 'conversations' => count($plan['conversations'])], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'plan' => json_encode($plan, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'hold_decision' => $this->withAddresses($row->hold_decision, $plan),
            ]);
            $this->record('erasure.approved', $id, $by, ['reference' => $row->reference, 'requested_by' => $row->requested_by, 'counts' => $counts]);
        });
        RunErasure::dispatch($this->context->tenantId(), $id);
    }

    public function reject(User $by, string $id, string $reason): void
    {
        DB::transaction(function () use ($by, $id, $reason): void {
            $row = $this->locked($id, ['requested']);
            if ($row->requested_by === $by->identifier()) {
                throw ErasureRefused::because('own_request');
            }
            DB::table('erasure_requests')->where('id', $id)->update(['status' => 'rejected', 'decided_by' => $by->identifier(), 'decided_by_label' => $by->name, 'decided_at' => DB::raw('now()'), 'decision_note' => PayloadMasker::text($reason)]);
            $this->record('erasure.rejected', $id, $by, ['reference' => $row->reference, 'reason' => $reason]);
        });
    }

    /** Only whoever asked takes a request back, and only while nobody has decided. */
    public function cancel(User $by, string $id, string $reason): void
    {
        DB::transaction(function () use ($by, $id, $reason): void {
            $row = $this->locked($id, ['requested']);
            if ($row->requested_by !== $by->identifier()) {
                throw ErasureRefused::because('not_yours');
            }
            DB::table('erasure_requests')->where('id', $id)->update(['status' => 'canceled', 'canceled_at' => DB::raw('now()'), 'decision_note' => PayloadMasker::text($reason)]);
            $this->record('erasure.canceled', $id, $by, ['reference' => $row->reference, 'reason' => $reason]);
        });
    }

    /** FS-03: go on from the stage that failed. What is erased already stays erased. */
    public function retry(User $by, string $id): void
    {
        DB::transaction(function () use ($by, $id): void {
            $row = $this->locked($id, ['failed']);
            /** @var Plan $plan */
            $plan = json_decode(is_string($stored = DB::table('erasure_requests')->where('id', $id)->value('plan')) ? $stored : '{}', true);
            // What has come since the first try goes as well, and a hold that was decided about stays out.
            $plan = $this->planner->refresh($row, $plan);
            if (ErasurePlanner::undecided($this->planner->holds($plan), $row->hold_decision) !== []) {
                throw ErasureRefused::because('hold_undecided');
            }
            if ($this->planner->openTickets($plan) !== []) {
                throw ErasureRefused::because('open_tickets');
            }
            $stage = DB::table('erasure_stages')->where('erasure_request_id', $id)->where('status', 'failed')->value('stage');
            DB::table('erasure_stages')->where('erasure_request_id', $id)->where('status', 'failed')->update(['status' => 'waiting', 'attempts' => 0, 'error_reference' => null]);
            DB::table('erasure_requests')->where('id', $id)->update(['status' => 'running', 'progress_at' => DB::raw('now()'), 'plan' => json_encode($plan, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'hold_decision' => $this->withAddresses($row->hold_decision, $plan)]);
            $this->record('erasure.retried', $id, $by, ['reference' => $row->reference, 'stage' => is_string($stage) ? $stage : 'start']);
        });
        RunErasure::dispatch($this->context->tenantId(), $id);
    }

    /** @return Row */
    public function find(string $id): object
    {
        /** @var Row|null $row */
        $row = Str::isUuid($id) ? DB::table('erasure_requests')->where('id', $id)->first($this->columns()) : null;

        return $row ?? throw new ModelNotFoundException;
    }

    /** @return list<string|Expression> */
    public function columns(): array
    {
        return ['id', 'customer_id', 'reference', 'source', 'scope', 'conversation_ids', 'merged_scope', 'notes', 'status', 'requested_by', 'requested_by_label', 'review', 'retained', 'hold_decision', 'decided_by', 'decided_by_label', 'decision_note', 'report',
            ...array_map(static fn (string $c) => DB::raw(sprintf(self::TIME, $c)), ['requested_at', 'decided_at', 'canceled_at', 'started_at', 'completed_at'])];
    }

    /** @param Row|Request $row */
    public function needsMergedScope(object $row): bool
    {
        if ($row->scope !== 'full' || $row->merged_scope !== null) {
            return false;
        }
        // The profile that the others went into always means the whole person: there is nothing to choose.
        $family = $this->planner->family($row->customer_id);

        return count($family['members']) > 1 && $family['survivor'] !== $row->customer_id;
    }

    /** EC-10: an erasure that has been decided stands above everything else that is asked about the customer. */
    public static function stateOf(string $customerId): ?string
    {
        if (DB::table('customers')->where('id', $customerId)->whereNotNull('erased_at')->exists()) {
            return 'erased';
        }

        // Also under the number of another profile of the same person.
        return DB::table('erasure_requests')->whereIn('status', self::UNDER_WAY)
            ->where(static fn (Builder $q): Builder => $q->where('customer_id', $customerId)->orWhereRaw("(scope = 'full' AND plan->'customers' @> ?::jsonb)", [json_encode([$customerId])]))->exists() ? 'running' : null;
    }

    /**
     * @param  list<string>  $states
     * @return Row
     */
    private function locked(string $id, array $states): object
    {
        $row = $this->find($id);
        $status = DB::table('erasure_requests')->where('id', $id)->lockForUpdate()->value('status');
        if (! in_array($status, $states, true)) {
            throw ErasureRefused::because('wrong_state');
        }

        return $this->find($id);
    }

    /**
     * The address of a chat under a hold leaves the chat, or the person's next message would land
     * in it. A hold keeps everything, so it is written down here until the hold is over.
     *
     * @param  Plan  $plan
     */
    private function withAddresses(?string $decision, array $plan): ?string
    {
        if ($decision === null || $plan['held'] === [] || ! $plan['full']) {
            return $decision;
        }
        /** @var array<string, mixed> $data */
        $data = json_decode($decision, true);
        $known = is_array($data['addresses'] ?? null) ? $data['addresses'] : [];
        foreach (DB::table('conversations')->whereIn('id', $plan['held'])->where('external_chat_id', 'NOT LIKE', 'erased:%')->get(['id', 'external_chat_id', 'business_connection_id']) as $chat) {
            $known[] = (array) $chat;
        }

        return json_encode(['addresses' => $known] + $data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /** @param array<string, mixed> $payload */
    private function record(string $key, string $id, User $by, array $payload): void
    {
        $this->audit->record($key, 'erasure_request', $id, AuditActor::Staff, $payload, actorId: $by->identifier());
    }
}
