<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Reports\Store\Filler;
use App\Domain\Reports\Store\Projector;
use App\Domain\Reports\Store\ReportHealth;
use App\Domain\Reports\Store\Touches;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\VisitsActiveTenants;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Doc 15 FR-04, T-02: the net under the projection jobs. Every minute it counts what a lost job left behind, fills the
 * store of a company that has none yet, and carries on with a rebuild. It also says when the reports fall behind (NFR-03).
 */
final class ReportsProject extends Command
{
    use VisitsActiveTenants;

    /** The whole run stays inside its minute; what is left waits for the next. */
    private const RUN_SECONDS = 50;

    private const TENANT_SECONDS = 15;

    protected $signature = 'reports:project {--tenant= : one tenant id (default: every active tenant with work)}';

    protected $description = 'Doc 15 FR-04: counts everything that is waiting to be counted';

    public function handle(TenantContext $context): int
    {
        $one = $this->option('tenant');
        $end = hrtime(true) + self::RUN_SECONDS * 1_000_000_000;
        $done = 0;
        $work = function () use (&$done, $end, $context): void {
            $left = (int) ceil(($end - hrtime(true)) / 1_000_000_000);
            if ($left <= 0) {
                return;
            }
            $filler = app(Filler::class);
            if (! $filler->filled()) {
                $filler->fill();
            }
            $filler->renew();
            $done += app(Projector::class)->drain(min($left, self::TENANT_SECONDS));
            $lag = app(Touches::class)->lagSeconds();
            if ($lag > ReportHealth::LAG_SECONDS) {
                Log::error('reports: the numbers are behind the events', ['metric' => 'reports.projection_lag', 'tenant_id' => $context->tenantId(), 'seconds' => $lag]);
            }
        };
        if (is_string($one) && $one !== '') {
            $this->withinTenant($one, $work);
            $failed = 0;
        } else {
            $failed = $this->visitActiveTenants(
                'Doc 15 FR-04 projection: every tenant whose reports wait for something',
                "SELECT tenant_id FROM report_touches UNION SELECT tenant_id FROM report_state WHERE key IN ('renewing', 'rebuilding')
                  UNION SELECT t.id FROM tenants t WHERE NOT EXISTS (SELECT 1 FROM report_state s WHERE s.tenant_id = t.id AND s.key = 'filled')",
                $work,
            );
        }
        $this->info(sprintf('reports:project: %d objects counted', $done));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
