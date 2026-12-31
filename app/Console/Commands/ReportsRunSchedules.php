<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Reports\Schedules\ScheduleRunner;
use App\Support\Tenancy\VisitsActiveTenants;
use Illuminate\Console\Command;

/** Doc 15 FR-17, T-05: starts what is due, writes down what was missed, and takes up exports whose job was lost. */
final class ReportsRunSchedules extends Command
{
    use VisitsActiveTenants;

    protected $signature = 'reports:run-schedules';

    protected $description = 'Doc 15 FR-17: due report schedules become exports; missed due times are written down';

    public function handle(): int
    {
        $sum = ['started' => 0, 'paused' => 0, 'missed' => 0];
        $failed = $this->visitActiveTenants(
            'Doc 15 FR-17 report schedules: every tenant with a schedule or an unfinished export',
            "SELECT tenant_id FROM report_schedules WHERE state = 'active' AND deleted_at IS NULL UNION SELECT tenant_id FROM report_exports WHERE state IN ('queued', 'running')",
            static function () use (&$sum): void {
                foreach (app(ScheduleRunner::class)->run() as $what => $n) {
                    $sum[$what] += $n;
                }
            },
        );
        $this->info(sprintf('reports:run-schedules: %d started, %d paused, %d missed', $sum['started'], $sum['paused'], $sum['missed']));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
