<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Ai\Supervisor\AnomalyScan;
use App\Domain\Ai\Supervisor\SentimentWatch;
use App\Support\Tenancy\VisitsActiveTenants;
use Illuminate\Console\Command;

/** Doc 09 FR-17 (S09 step 11): the hourly supervisor pass — anomaly scan + sentiment watch, per tenant, within tenant context. */
final class AiSupervisorHourly extends Command
{
    use VisitsActiveTenants;

    protected $signature = 'ai:supervisor-hourly';

    protected $description = 'Doc 09 FR-17 hourly: anomaly_scan deltas vs baseline + live sentiment watch (per tenant)';

    public function handle(): int
    {
        $alerts = 0;
        $items = 0;
        $paused = 0;
        $failed = $this->visitActiveTenants(
            'Doc 09 FR-17 hourly supervisor: tenants with classified messages',
            "SELECT tenant_id FROM ai_decisions WHERE task = 'classify_message' AND created_at >= clock_timestamp() - interval '8 days'",
            function () use (&$alerts, &$items, &$paused): void {
                $scan = app(AnomalyScan::class)->run();
                $watch = app(SentimentWatch::class)->run();
                $alerts += count($scan['alerts']);
                $items += count($watch['items']);
                $paused += $scan['paused'] !== null ? 1 : 0;
            },
        );
        $this->info(sprintf('ai:supervisor-hourly: %d alert(s), %d sentiment item(s), %d tenant(s) paused (FS-01)', $alerts, $items, $paused));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
