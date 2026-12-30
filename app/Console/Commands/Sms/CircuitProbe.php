<?php

declare(strict_types=1);

namespace App\Console\Commands\Sms;

use App\Domain\Sms\Failover\CircuitBreaker;
use App\Support\Operations\RunsAlone;
use App\Support\Tenancy\VisitsActiveTenants;
use DateTimeImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Doc 14 FR-09 — `sms:circuit-probe`: every minute, every OPEN circuit past
 * its cooldown becomes half_open and is probed (the driver's health endpoint;
 * or the next real send when none is configured). A DEADLINE sweep with a
 * DB-time `now`, not a poll (the TicketTimers posture): nothing closes on a
 * counter's say-so.
 */
final class CircuitProbe extends Command
{
    use RunsAlone;
    use VisitsActiveTenants;

    protected $signature = 'sms:circuit-probe';

    protected $description = 'Doc 14 FR-09: move open SMS gateway circuits past their cooldown to half_open and probe them';

    public function handle(CircuitBreaker $breaker): int
    {
        /** @var object{now: string} $row */
        $row = DB::selectOne('SELECT clock_timestamp() AS now');
        $now = new DateTimeImmutable($row->now);
        $totals = ['half_opened' => 0, 'closed' => 0, 'reopened' => 0];
        $failed = $this->visitActiveTenants(
            'Doc 14 FR-09 circuit probe: tenants with an SMS gateway',
            'SELECT tenant_id FROM sms_gateways WHERE deleted_at IS NULL',
            function () use ($breaker, $now, &$totals): void {
                foreach ($breaker->probe($now) as $k => $v) {
                    $totals[$k] += $v;
                }
            },
            beforeEach: $this->stillAlone(...),
        );
        $this->info(sprintf('sms circuits: %d half-opened, %d closed, %d re-opened', $totals['half_opened'], $totals['closed'], $totals['reopened']));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
