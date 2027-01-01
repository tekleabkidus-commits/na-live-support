<?php

declare(strict_types=1);

namespace App\Domain\Reports\Schedules;

use App\Domain\Reports\Exports\ExportMaker;
use App\Domain\Reports\Exports\ExportStore;
use App\Domain\Reports\Store\ReportClock;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * T-05, once a minute and company: what is due becomes one export. The row is locked while it is decided, and the next due
 * time is written in the same step, so two runs at once start nothing twice.
 *
 * After an outage only the newest due time is made up for; the older ones are written down as missed. Nothing is skipped
 * without a word.
 */
final class ScheduleRunner
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly ScheduleStore $store,
        private readonly ScheduleGuard $guard,
        private readonly ReportDelivery $delivery,
        private readonly ExportStore $exports,
        private readonly ReportClock $clock,
    ) {}

    /** @return array{started: int, paused: int, missed: int} */
    public function run(): array
    {
        $done = ['started' => 0, 'paused' => 0, 'missed' => 0];
        /** @var object{id: string} $row */
        foreach (DB::select("SELECT id FROM report_schedules WHERE tenant_id = ? AND state = 'active' AND deleted_at IS NULL AND next_run_at <= clock_timestamp() ORDER BY next_run_at, id LIMIT 200", [$this->context->tenantId()]) as $row) {
            try {
                DB::transaction(function () use ($row, &$done): void {
                    $this->one($row->id, $done);
                });
            } catch (Throwable $e) {
                Log::error('reports: a schedule could not be started', ['metric' => 'reports.schedule_failed', 'schedule_id' => $row->id, 'exception' => $e::class, 'error' => $e->getMessage()]);
                $this->notStarted($row->id);
            }
        }
        $this->replan();
        foreach ($this->exports->rescue() as $export) {
            app(ExportMaker::class)->giveUp($export);
        }

        return $done;
    }

    /** @param array{started: int, paused: int, missed: int} $done */
    private function one(string $id, array &$done): void
    {
        $row = DB::selectOne('SELECT '.ScheduleRow::COLUMNS." FROM report_schedules s WHERE s.tenant_id = ? AND s.id = ? AND s.state = 'active' AND s.deleted_at IS NULL AND s.next_run_at <= clock_timestamp() FOR UPDATE SKIP LOCKED", [$this->context->tenantId(), $id]);
        if (! is_object($row)) {
            return; // another run has it, or somebody has just changed it
        }
        $schedule = ScheduleRow::from($row);
        $next = $schedule->next ?? $this->store->now();
        $zone = $this->clock->timezone();
        $due = $schedule->cadence->between($next, $this->store->now(), new DateTimeZone($zone));
        $newest = array_pop($due) ?? $next;
        foreach ($due as $i => $late) {
            $this->delivery->missed($schedule, $late, 'outage', ring: $i === 0); // one ring for one outage
            $done['missed']++;
        }

        $trouble = $this->guard->trouble($schedule);
        $this->plan($schedule, $newest, $schedule->cadence->after($newest, new DateTimeZone($zone)));
        if ($trouble !== null) {
            $this->guard->pause($schedule, $trouble['reason'], $trouble['detail']);
            $this->delivery->missed($schedule, $newest, 'stopped_'.$trouble['reason'], ring: false); // the pause has rung
            $done['paused']++;

            return;
        }
        $owner = User::query()->findOrFail($schedule->ownerId);
        $this->exports->request($owner, $schedule->target(), $schedule->format, $schedule->ask($newest, $zone), $schedule->viewer, $schedule->language(), ['now' => $newest, 'swaps' => $schedule->swaps(), 'schedule_id' => $schedule->id]);
        $done['started']++;
    }

    /** Something broke before the export existed: a gap with a reason, and the next due time stands. */
    private function notStarted(string $id): void
    {
        $schedule = $this->store->find($id);
        if ($schedule === null || $schedule->next === null) {
            return;
        }
        $due = $schedule->next;
        DB::transaction(function () use ($schedule, $due): void {
            $this->delivery->notStarted($schedule, $due);
            $this->plan($schedule, $due, $schedule->cadence->after($this->store->now(), new DateTimeZone($this->clock->timezone())));
        });
    }

    /** The company moved to another time zone: 08:00 means the new 08:00 from now on. */
    private function replan(): void
    {
        $zone = $this->clock->timezone();
        /** @var list<object> $rows */
        $rows = DB::select('SELECT '.ScheduleRow::COLUMNS." FROM report_schedules s WHERE s.tenant_id = ? AND s.state = 'active' AND s.deleted_at IS NULL AND s.filters->>'zone' IS DISTINCT FROM ? AND s.next_run_at > clock_timestamp() LIMIT 200", [$this->context->tenantId(), $zone]);
        foreach ($rows as $row) {
            $schedule = ScheduleRow::from($row);
            // Somebody who saves it in this moment has the new zone already, and maybe another hour: theirs stands.
            DB::update("UPDATE report_schedules SET next_run_at = ?, filters = filters || jsonb_build_object('zone', ?::text) WHERE tenant_id = ? AND id = ? AND filters->>'zone' IS DISTINCT FROM ?",
                [$schedule->cadence->after($this->store->now(), new DateTimeZone($zone))->format('Y-m-d H:i:sP'), $zone, $this->context->tenantId(), $schedule->id, $zone]);
        }
    }

    private function plan(ScheduleRow $schedule, DateTimeImmutable $ran, DateTimeImmutable $next): void
    {
        DB::update('UPDATE report_schedules SET last_run_at = ?, next_run_at = ? WHERE tenant_id = ? AND id = ?', [$ran->format('Y-m-d H:i:sP'), $next->format('Y-m-d H:i:sP'), $this->context->tenantId(), $schedule->id]);
    }
}
