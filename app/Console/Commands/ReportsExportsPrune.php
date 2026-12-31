<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Reports\Exports\ExportFiles;
use App\Support\Tenancy\VisitsActiveTenants;
use Illuminate\Console\Command;

/** Doc 15 FR-16: exported files live for a week. The list of who asked for what stays. */
final class ReportsExportsPrune extends Command
{
    use VisitsActiveTenants;

    protected $signature = 'reports:exports-prune';

    protected $description = 'Doc 15 FR-16: deletes exported report files whose time is over';

    public function handle(): int
    {
        $files = 0;
        $failed = $this->visitActiveTenants(
            'Doc 15 FR-16 expired report files: every tenant that has one',
            'SELECT tenant_id FROM report_exports WHERE path IS NOT NULL AND expires_at <= clock_timestamp()',
            static function () use (&$files): void {
                $files += app(ExportFiles::class)->prune();
            },
        );
        $this->info(sprintf('reports:exports-prune: %d file(s) deleted', $files));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
