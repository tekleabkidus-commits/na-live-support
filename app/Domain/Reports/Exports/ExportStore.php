<?php

declare(strict_types=1);

namespace App\Domain\Reports\Exports;

use App\Domain\Reports\Query\ReportAsk;
use App\Domain\Reports\Query\ReportViewer;
use App\Jobs\Reports\MakeExport;
use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Tenancy\TenantContext;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The life of an export: queued → running → done, failed (after three tries, with a reference), refused (the right was lost)
 * or canceled. What was asked and the frozen scope never change after the request — the database does not allow it (SEC-03).
 */
final class ExportStore
{
    /** The first try and two automatic ones (FS-04). */
    public const TRIES = 3;

    /** A run that says nothing for so long is dead: the job family ends a job after five minutes. */
    private const LEASE_SECONDS = 330;

    private const LETTERS = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ'; // read out over the phone: no 0/O, no 1/I

    public function __construct(private readonly TenantContext $context, private readonly AuditLogger $audit) {}

    /**
     * @param  array{now?: DateTimeImmutable, swaps?: array<string, string>, without_people?: bool, schedule_id?: string, manual?: bool}  $more
     */
    public function request(User $user, ExportTarget $target, string $format, ReportAsk $ask, ReportViewer $viewer, string $language, array $more = []): string
    {
        $id = (string) Str::uuid7();
        $now = $more['now'] ?? new DateTimeImmutable($this->now());
        $params = array_filter([
            'ask' => $ask->toKeep(), 'range' => ['from' => $ask->range->firstDay(), 'to' => $ask->range->lastDay()], 'now' => $now->format('Y-m-d\TH:i:s.uP'),
            'swaps' => $more['swaps'] ?? null, 'without_people' => ($more['without_people'] ?? false) ?: null, 'manual' => ($more['manual'] ?? false) ?: null,
        ], static fn (mixed $value): bool => $value !== null && $value !== []);
        $reference = 'EXP-'.implode('', array_map(static fn (): string => self::LETTERS[random_int(0, 31)], range(1, 6)));
        $schedule = $more['schedule_id'] ?? null;

        DB::transaction(function () use ($id, $user, $target, $format, $viewer, $language, $params, $reference, $schedule): void {
            DB::table('report_exports')->insert([
                'id' => $id, 'tenant_id' => $this->context->tenantId(), 'requested_by' => $user->identifier(), 'schedule_id' => $schedule,
                'target' => $target->stored(), 'dashboard_id' => $target->dashboardId(), 'format' => $format, 'params' => json_encode($params, JSON_THROW_ON_ERROR),
                'scope' => json_encode($viewer->toArray(), JSON_THROW_ON_ERROR), 'language' => $language, 'reference' => $reference,
            ]);
            $this->audit->record('report.export.requested', 'report_export', $id, $schedule === null || isset($params['manual']) ? AuditActor::Staff : AuditActor::System, [
                'target' => $target->stored(), 'format' => $format, 'params' => $params, 'scope' => $viewer->toArray(), 'reference' => $reference, 'schedule_id' => $schedule,
            ], actorId: $schedule === null || isset($params['manual']) ? $user->identifier() : null);
            MakeExport::dispatch($id);
        });

        return $id;
    }

    public function find(string $id): ?ExportRow
    {
        $row = Str::isUuid($id) ? DB::selectOne('SELECT '.ExportRow::COLUMNS.' FROM report_exports WHERE tenant_id = ? AND id = ?', [$this->context->tenantId(), $id]) : null;

        return is_object($row) ? ExportRow::from($row) : null;
    }

    /** One worker at a time: takes a waiting export, or one whose worker died. Null = nothing to do (now). */
    public function take(string $id): ?ExportRow
    {
        $row = DB::selectOne("UPDATE report_exports SET state = 'running', attempts = attempts + 1, progress = 3, started_at = clock_timestamp()
              WHERE tenant_id = ? AND id = ? AND (state = 'queued' OR (state = 'running' AND started_at < clock_timestamp() - make_interval(secs => ?))) RETURNING ".ExportRow::COLUMNS, [$this->context->tenantId(), $id, self::LEASE_SECONDS]);

        return is_object($row) ? ExportRow::from($row) : null;
    }

    /** @return bool false when somebody canceled it meanwhile */
    public function progress(string $id, int $percent): bool
    {
        return DB::update("UPDATE report_exports SET progress = greatest(progress, ?) WHERE tenant_id = ? AND id = ? AND state = 'running'", [max(0, min(99, $percent)), $this->context->tenantId(), $id]) === 1;
    }

    /** Where the file is going to stand, before it does: so there is never one that nobody can find (FR-16). */
    public function place(string $id, string $path): bool
    {
        return DB::update("UPDATE report_exports SET path = ? WHERE tenant_id = ? AND id = ? AND state = 'running'", [$path, $this->context->tenantId(), $id]) === 1;
    }

    /**
     * A list that was begun before an erasure reached the copies can still have the erased person in it (Doc 17 FR-15). The
     * erasure deletes the lists that are finished; one that is not finished yet does not become a file any more.
     *
     * @param  ReportViewer  $viewer  whose eyes the file was really written with; at the door it is asked whether they still see that much
     * @param  list<array{title: string, reason: string, text: string}>  $skipped
     */
    public function done(string $id, ReportViewer $viewer, string $name, int $bytes, int $rows, array $skipped): bool
    {
        return DB::update("UPDATE report_exports SET state = 'done', progress = 100, written_scope = ?::jsonb, file_name = ?, bytes = ?, row_count = ?, skipped = ?::jsonb, failure = NULL, finished_at = clock_timestamp(), expires_at = clock_timestamp() + make_interval(days => ?)
              WHERE tenant_id = ? AND id = ? AND state = 'running' AND NOT (target LIKE 'list:%' AND EXISTS (
                    SELECT 1 FROM erasure_stages s WHERE s.tenant_id = report_exports.tenant_id AND s.stage = 'copies' AND s.started_at >= report_exports.started_at))", [json_encode($viewer->toArray(), JSON_THROW_ON_ERROR), $name, $bytes, $rows, json_encode($skipped, JSON_THROW_ON_ERROR), ExportFiles::DAYS, $this->context->tenantId(), $id]) === 1;
    }

    /** @return bool false when it has ended meanwhile */
    public function again(string $id): bool
    {
        return DB::update("UPDATE report_exports SET state = 'queued', progress = 0 WHERE tenant_id = ? AND id = ? AND state = 'running'", [$this->context->tenantId(), $id]) === 1;
    }

    public function failed(ExportRow $export, string $why): bool
    {
        return $this->ended($export, 'failed', $why, 'report.export.failed');
    }

    public function refused(ExportRow $export, string $why): bool
    {
        return $this->ended($export, 'refused', $why, 'report.export.refused');
    }

    public function cancel(ExportRow $export, User $by): bool
    {
        return DB::transaction(function () use ($export, $by): bool {
            $done = DB::update("UPDATE report_exports SET state = 'canceled', finished_at = clock_timestamp() WHERE tenant_id = ? AND id = ? AND state IN ('queued', 'running')", [$this->context->tenantId(), $export->id]) === 1;
            if ($done) {
                $this->audit->record('report.export.canceled', 'report_export', $export->id, AuditActor::Staff, ['target' => $export->target, 'reference' => $export->reference], actorId: $by->identifier());
            }

            return $done;
        });
    }

    public function downloaded(ExportRow $export, User $by): void
    {
        $this->audit->record('report.export.downloaded', 'report_export', $export->id, AuditActor::Staff, [
            'target' => $export->target, 'format' => $export->format, 'params' => $export->params, 'reference' => $export->reference, 'schedule_id' => $export->scheduleId, 'bytes' => $export->bytes,
        ], actorId: $by->identifier());
    }

    /**
     * Exports whose job was lost with the queue, or whose worker died: they are started again, and after three tries they end
     * as failed — an export never waits for ever without a word (FS-04).
     *
     * @return list<ExportRow> those that have used up their tries
     */
    public function rescue(): array
    {
        $dead = [];
        /** @var list<object> $rows */
        $rows = DB::select('SELECT '.ExportRow::COLUMNS." FROM report_exports WHERE tenant_id = ? AND ((state = 'running' AND started_at < clock_timestamp() - make_interval(secs => ?)) OR (state = 'queued' AND coalesce(started_at, created_at) < clock_timestamp() - interval '10 minutes' AND mod(floor(extract(epoch FROM clock_timestamp() - created_at) / 60)::int, 10) = 0))
              ORDER BY created_at LIMIT 50", [$this->context->tenantId(), self::LEASE_SECONDS]);
        foreach ($rows as $row) {
            $export = ExportRow::from($row);
            if ($export->attempts >= self::TRIES) {
                $dead[] = $export;
            } else {
                MakeExport::dispatch($export->id);
            }
        }

        return $dead;
    }

    private function ended(ExportRow $export, string $state, string $why, string $action): bool
    {
        return DB::transaction(function () use ($export, $state, $why, $action): bool {
            $done = DB::update("UPDATE report_exports SET state = ?, failure = ?, finished_at = clock_timestamp() WHERE tenant_id = ? AND id = ? AND state IN ('queued', 'running')", [$state, $why, $this->context->tenantId(), $export->id]) === 1;
            if ($done) {
                $this->audit->record($action, 'report_export', $export->id, AuditActor::System, [
                    'target' => $export->target, 'format' => $export->format, 'params' => $export->params, 'reference' => $export->reference, 'reason' => $why, 'attempts' => $export->attempts, 'schedule_id' => $export->scheduleId,
                ]);
            }

            return $done;
        });
    }

    private function now(): string
    {
        /** @var object{now: string} $row */
        $row = DB::selectOne('SELECT clock_timestamp()::text AS now');

        return $row->now;
    }
}
