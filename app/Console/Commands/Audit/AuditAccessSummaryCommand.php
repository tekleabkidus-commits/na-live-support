<?php

declare(strict_types=1);

namespace App\Console\Commands\Audit;

use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Tenancy\VisitsActiveTenants;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Doc 17 FR-06: yesterday's readers of high-visibility entries, one entry per reader. */
final class AuditAccessSummaryCommand extends Command
{
    use VisitsActiveTenants;

    protected $signature = 'audit:access-summary';

    protected $description = 'Write one audit entry per reader and day of the audit log (Doc 17 FR-06)';

    public function handle(AuditLogger $audit): int
    {
        $written = 0;
        $failed = $this->visitActiveTenants(
            'Doc 17 FR-06: companies whose audit log was read',
            "SELECT tenant_id FROM audit_access_counts WHERE summarized_at IS NULL AND day < (now() AT TIME ZONE 'UTC')::date",
            function () use ($audit, &$written): void {
                DB::transaction(function () use ($audit, &$written): void {
                    /** @var list<object{user_id: string, day: string, high_entries: int, requests: int, oldest_day: string|null}> $rows */
                    $rows = DB::select("SELECT user_id, day::text, high_entries, requests, oldest_day::text FROM audit_access_counts WHERE summarized_at IS NULL AND day < (now() AT TIME ZONE 'UTC')::date ORDER BY day, user_id FOR UPDATE SKIP LOCKED");
                    foreach ($rows as $row) {
                        $audit->record('audit.access_summary', 'user', $row->user_id, AuditActor::System, ['day' => $row->day, 'high_entries' => $row->high_entries, 'requests' => $row->requests, 'oldest_day' => $row->oldest_day]);
                        DB::update('UPDATE audit_access_counts SET summarized_at = now() WHERE user_id = ? AND day = ?', [$row->user_id, $row->day]);
                        $written++;
                    }
                });
            },
        );
        $this->info(sprintf('audit:access-summary: %d reader-day(s)', $written));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
