<?php

declare(strict_types=1);

namespace App\Domain\Reports\Schedules;

use App\Support\Tenancy\TenantContext;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Reads schedules and writes down what became of a due time. */
final class ScheduleStore
{
    public function __construct(private readonly TenantContext $context) {}

    /** The schedule as it stands now, and nobody else may start or change it before this transaction ends. */
    public function hold(string $id): ?ScheduleRow
    {
        DB::table('report_schedules')->where('tenant_id', $this->context->tenantId())->where('id', $id)->lockForUpdate()->value('id');

        return $this->find($id);
    }

    public function find(string $id): ?ScheduleRow
    {
        $row = Str::isUuid($id) ? DB::selectOne('SELECT '.ScheduleRow::COLUMNS.' FROM report_schedules s WHERE s.tenant_id = ? AND s.id = ? AND s.deleted_at IS NULL', [$this->context->tenantId(), $id]) : null;

        return is_object($row) ? ScheduleRow::from($row) : null;
    }

    /** @return list<ScheduleRow> */
    public function all(): array
    {
        /** @var list<object> $rows */
        $rows = DB::select('SELECT '.ScheduleRow::COLUMNS." FROM report_schedules s WHERE s.tenant_id = ? AND s.deleted_at IS NULL ORDER BY (s.state = 'paused'), s.next_run_at NULLS LAST, lower(s.name), s.id LIMIT 500", [$this->context->tenantId()]);

        return array_map(ScheduleRow::from(...), $rows);
    }

    public function now(): DateTimeImmutable
    {
        /** @var object{now: string} $row */
        $row = DB::selectOne('SELECT clock_timestamp()::text AS now');

        return new DateTimeImmutable($row->now);
    }

    /**
     * What became of one due time. Written once and never changed; a second try to write the same one does nothing.
     *
     * @param  'delivered'|'failed'|'missed'  $outcome
     * @param  list<array<string, mixed>>  $recipients
     */
    public function record(string $scheduleId, DateTimeImmutable $due, string $outcome, ?string $reason = null, ?string $exportId = null, array $recipients = []): ?string
    {
        $id = (string) Str::uuid7();
        $written = DB::table('report_deliveries')->insertOrIgnore([
            'id' => $id, 'tenant_id' => $this->context->tenantId(), 'schedule_id' => $scheduleId, 'export_id' => $exportId, 'due_at' => $due->format('Y-m-d H:i:s.uP'),
            'outcome' => $outcome, 'reason' => $reason, 'recipients' => json_encode($recipients, JSON_THROW_ON_ERROR),
        ]);

        return $written === 1 ? $id : null;
    }
}
