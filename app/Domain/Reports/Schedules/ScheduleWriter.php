<?php

declare(strict_types=1);

namespace App\Domain\Reports\Schedules;

use App\Domain\Reports\Exports\ExportPanels;
use App\Domain\Reports\Exports\ExportRefused;
use App\Domain\Reports\Exports\ExportRights;
use App\Domain\Reports\Exports\ExportStore;
use App\Domain\Reports\Exports\ExportTarget;
use App\Domain\Reports\Query\ReportAsk;
use App\Domain\Reports\Query\ReportViewer;
use App\Domain\Reports\Store\ReportClock;
use App\Domain\Reports\Support\Cast;
use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Tenancy\TenantContext;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * What people do with schedules. Whoever saves one becomes its owner, and the numbers are computed for what that person may
 * see at that moment, from then on (FR-17): so nobody can add a reader to a report that shows more than they see themselves.
 */
final class ScheduleWriter
{
    private const PEOPLE = 50;

    public function __construct(
        private readonly TenantContext $context,
        private readonly ScheduleStore $store,
        private readonly ScheduleGuard $guard,
        private readonly Recipients $recipients,
        private readonly ExportRights $rights,
        private readonly ExportPanels $panels,
        private readonly ExportStore $exports,
        private readonly ReportDelivery $delivery,
        private readonly ReportClock $clock,
        private readonly AuditLogger $audit,
    ) {}

    /** @param array<string, mixed> $input name, target, ask, format, cadence, time, day, recipients */
    public function create(User $user, array $input): string
    {
        $row = $this->read($user, $input);
        $id = (string) Str::uuid7();
        DB::transaction(function () use ($id, $user, $row): void {
            DB::table('report_schedules')->insert(['id' => $id, 'tenant_id' => $this->context->tenantId()] + $row);
            $this->audit->record('report.schedule.created', 'report_schedule', $id, AuditActor::Staff, $this->told($row), actorId: $user->identifier());
        });

        return $id;
    }

    /** @param array<string, mixed> $input */
    public function update(User $user, ScheduleRow $schedule, array $input): void
    {
        $row = $this->read($user, $input);
        $now = $this->store->now();
        DB::transaction(function () use ($user, $schedule, $row, $now): void {
            $schedule = $this->store->hold($schedule->id) ?? $schedule; // the run of this minute may have taken it meanwhile
            $this->gaps($schedule, $now, $schedule->state === 'paused' ? 'paused' : 'changed');
            if ($schedule->state === 'paused') {
                $row += ['state' => 'active', 'paused_reason' => null, 'paused_detail' => null]; // saving it anew is the repair
            }
            DB::table('report_schedules')->where('tenant_id', $this->context->tenantId())->where('id', $schedule->id)->update($row + ['updated_at' => DB::raw('clock_timestamp()')]);
            $this->audit->record('report.schedule.updated', 'report_schedule', $schedule->id, AuditActor::Staff, $this->told($row) + ['owner_before' => $schedule->ownerId], actorId: $user->identifier());
        });
    }

    public function pause(User $user, ScheduleRow $schedule): bool
    {
        return $this->guard->pause($schedule, ScheduleGuard::BY_HAND, ['name' => Cast::str($user->getAttribute('name')) ?? ''], $user);
    }

    /**
     * On again. `take` makes the person the owner, with what they may see today; `swap` puts the replacement in the place of a
     * retired number — somebody's decision, never the system's (EC-06). It stays off while something still stops it.
     */
    public function resume(User $user, ScheduleRow $schedule, bool $take = false, bool $swap = false): void
    {
        if ($schedule->state !== 'paused') {
            throw new ScheduleRefused('state', 'not_paused');
        }
        $now = $this->store->now();
        $change = [];
        $filters = $schedule->filters;
        if ($swap) {
            $detail = $schedule->pausedDetail;
            $old = Cast::str($detail['metric'] ?? null);
            $new = Cast::str($detail['instead'] ?? null);
            if ($schedule->pausedReason !== ScheduleGuard::RETIRED || $old === null || $new === null) {
                throw new ScheduleRefused('state', 'nothing_to_swap');
            }
            $filters['swaps'] = [$old => $new] + $schedule->swaps();
        }
        if ($take) {
            $this->allowed($user, $schedule->target());
            $change += ['owner_id' => $user->identifier(), 'owner_scope' => json_encode(ReportViewer::of($user)->toArray(), JSON_THROW_ON_ERROR)];
        }
        DB::transaction(function () use ($user, $schedule, $now, $change, $filters, $take, $swap): void {
            $this->gaps($schedule, $now);
            $zone = $this->clock->timezone();
            DB::table('report_schedules')->where('tenant_id', $this->context->tenantId())->where('id', $schedule->id)->where('state', 'paused')->update($change + [
                'filters' => json_encode(['zone' => $zone] + $filters, JSON_THROW_ON_ERROR), 'state' => 'active', 'paused_reason' => null, 'paused_detail' => null,
                'next_run_at' => self::stamp($schedule->cadence->after($now, new DateTimeZone($zone))), 'updated_at' => DB::raw('clock_timestamp()'),
            ]);
            $again = $this->store->find($schedule->id);
            $trouble = $again === null ? null : $this->guard->trouble($again);
            if ($trouble !== null) {
                throw new ScheduleRefused('state', 'still_'.$trouble['reason']); // rolls the whole step back
            }
            $this->audit->record('report.schedule.resumed', 'report_schedule', $schedule->id, AuditActor::Staff, ['name' => $schedule->name, 'was' => $schedule->pausedReason, 'taken' => $take, 'swapped' => $swap ? $schedule->pausedDetail : null, 'owner_before' => $schedule->ownerId], actorId: $user->identifier());
        });
    }

    public function delete(User $user, ScheduleRow $schedule): void
    {
        DB::transaction(function () use ($user, $schedule): void {
            DB::table('report_schedules')->where('tenant_id', $this->context->tenantId())->where('id', $schedule->id)->whereNull('deleted_at')->update(['deleted_at' => DB::raw('clock_timestamp()'), 'updated_at' => DB::raw('clock_timestamp()')]);
            $this->audit->record('report.schedule.deleted', 'report_schedule', $schedule->id, AuditActor::Staff, ['name' => $schedule->name, 'target' => $schedule->target, 'owner_id' => $schedule->ownerId], actorId: $user->identifier());
        });
    }

    /** The missing report, now (B5-I11). It asks for what the due time asked for, and stands in the history as a run of its own. */
    public function sendNow(User $user, ScheduleRow $schedule, ?DateTimeImmutable $due = null): string
    {
        $trouble = $this->guard->trouble($schedule);
        if ($trouble !== null) {
            throw new ScheduleRefused('state', 'still_'.$trouble['reason']);
        }
        $owner = User::query()->findOrFail($schedule->ownerId);
        $now = $this->store->now();

        return DB::transaction(function () use ($user, $schedule, $owner, $due, $now): string {
            $id = $this->exports->request($owner, $schedule->target(), $schedule->format, $schedule->ask($due ?? $now, $this->clock->timezone()), $schedule->viewer, $schedule->language(), ['now' => $now, 'swaps' => $schedule->swaps(), 'schedule_id' => $schedule->id, 'manual' => true]);
            $this->audit->record('report.schedule.sent_now', 'report_schedule', $schedule->id, AuditActor::Staff, ['name' => $schedule->name, 'export_id' => $id, 'for_due_at' => $due?->format(DATE_ATOM)], actorId: $user->identifier());

            return $id;
        });
    }

    /** Every due time that went by while it was off, or just before somebody changed it, is written down (B5-I11, FS-04): nobody wonders later where a week went. */
    private function gaps(ScheduleRow $schedule, DateTimeImmutable $now, string $why = 'paused'): void
    {
        if ($schedule->next === null || $schedule->next > $now) {
            return;
        }
        foreach ($schedule->cadence->between($schedule->next, $now, new DateTimeZone($this->clock->timezone())) as $due) {
            $this->delivery->missed($schedule, $due, $why, ring: false);
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed> the columns
     */
    private function read(User $user, array $input): array
    {
        $name = trim(Cast::str($input['name'] ?? null) ?? '');
        if ($name === '' || mb_strlen($name) > 120) {
            throw new ScheduleRefused('name', 'name');
        }
        try {
            $target = ExportTarget::from(Cast::map($input['target'] ?? null));
        } catch (ExportRefused) {
            throw new ScheduleRefused('target', 'target');
        }
        if ($target->kind === 'list') {
            throw new ScheduleRefused('target', 'target');
        }
        $this->allowed($user, $target);
        try {
            $ask = ReportAsk::from(Cast::map($input['ask'] ?? null));
        } catch (InvalidArgumentException) {
            throw new ScheduleRefused('ask', 'ask');
        }
        $format = Cast::str($input['format'] ?? null) ?? '';
        if (! in_array($format, ['pdf', 'xlsx', 'csv'], true)) {
            throw new ScheduleRefused('format', 'format');
        }
        try {
            $cadence = new Cadence(Cast::str($input['cadence'] ?? null) ?? '', Cast::str($input['time'] ?? null) ?? '', ($input['cadence'] ?? null) === 'daily' ? null : (isset($input['day']) ? Cast::int($input['day']) : null));
        } catch (InvalidArgumentException $e) {
            throw new ScheduleRefused($e->getMessage(), $e->getMessage());
        }
        $to = $this->recipients->clean($input['recipients'] ?? null);
        if (count($to['users']) + count($to['roles']) === 0) {
            throw new ScheduleRefused('recipients', 'recipients_none');
        }
        if (count($to['users']) + count($to['roles']) > self::PEOPLE) {
            throw new ScheduleRefused('recipients', 'recipients_many');
        }
        $faults = $this->panels->faults($target, $user);
        if ($faults !== []) {
            throw new ScheduleRefused('target', 'target_outdated');
        }
        $zone = $this->clock->timezone();

        return [
            'owner_id' => $user->identifier(), 'name' => $name, 'target' => $target->stored(), 'dashboard_id' => $target->dashboardId(),
            'filters' => json_encode(['ask' => $ask->toKeep(), 'zone' => $zone, 'language' => app()->getLocale()], JSON_THROW_ON_ERROR),
            'format' => $format, 'cadence' => $cadence->kind, 'run_time' => $cadence->time, 'run_day' => $cadence->day, 'recipients' => json_encode($to, JSON_THROW_ON_ERROR),
            'owner_scope' => json_encode(ReportViewer::of($user)->toArray(), JSON_THROW_ON_ERROR),
            'next_run_at' => self::stamp($cadence->after($this->store->now(), new DateTimeZone($zone))),
        ];
    }

    private function allowed(User $user, ExportTarget $target): void
    {
        if (! $this->rights->mayExport($user)) {
            throw new ScheduleRefused('state', 'no_export');
        }
        try {
            $this->panels->of($target, $user);
        } catch (ExportRefused) {
            throw new ScheduleRefused('target', 'target_gone');
        }
        if (! ExportRights::opens($target, ReportViewer::of($user))) {
            throw new ScheduleRefused('target', 'target_gone');
        }
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed> for the audit log: everything that was decided, readable
     */
    private function told(array $row): array
    {
        return ['name' => $row['name'], 'target' => $row['target'], 'filters' => Cast::map($row['filters']), 'format' => $row['format'], 'cadence' => $row['cadence'], 'run_time' => $row['run_time'], 'run_day' => $row['run_day'],
            'recipients' => Cast::map($row['recipients']), 'scope' => Cast::map($row['owner_scope']), 'next_run_at' => $row['next_run_at']];
    }

    private static function stamp(DateTimeImmutable $at): string
    {
        return $at->format('Y-m-d H:i:sP');
    }
}
