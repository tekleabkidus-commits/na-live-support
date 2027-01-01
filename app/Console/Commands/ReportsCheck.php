<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Reports\Store\Aggregator;
use App\Domain\Reports\Store\Projector;
use App\Domain\Reports\Store\Pruner;
use App\Domain\Reports\Store\Rhythm;
use App\Domain\Reports\Store\Sampler;
use App\Support\Tenancy\VisitsActiveTenants;
use Illuminate\Console\Command;

/**
 * Doc 15 NFR-06, T-06: the nightly check. A sample of every company's numbers is worked out again from the events; the
 * badge on the pages stands on this. It also closes the months that ended and lets go of facts nobody can list any more.
 *
 * Any difference ends the run with an error code: like `partitions:check`, a non-zero exit IS the alarm.
 */
final class ReportsCheck extends Command
{
    use VisitsActiveTenants;

    protected $signature = 'reports:check {--tenant= : one tenant id (default: every active tenant)}';

    protected $description = 'Doc 15 NFR-06: compares a sample of the stored numbers with the events behind them; one difference is an alarm';

    public function handle(): int
    {
        $sum = ['checked' => 0, 'drifted' => 0];
        $work = function () use (&$sum): void {
            app(Rhythm::class)->look();
            app(Projector::class)->drain(60);
            app(Aggregator::class)->closeMonths();
            app(Pruner::class)->prune();
            $found = app(Sampler::class)->check();
            app(Projector::class)->drain(30); // what was wrong is put right
            $sum['checked'] += $found['checked'];
            $sum['drifted'] += $found['drifted'];
        };
        $one = $this->option('tenant');
        if (is_string($one) && $one !== '') {
            $this->withinTenant($one, $work);
            $failed = 0;
        } else {
            $failed = $this->visitActiveTenants('Doc 15 NFR-06 nightly check: every tenant whose report store is filled', "SELECT tenant_id FROM report_state WHERE key = 'filled'", $work);
        }
        $this->line(sprintf('reports:check: %d looked at, %d differ', $sum['checked'], $sum['drifted']));

        return $failed === 0 && $sum['drifted'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
