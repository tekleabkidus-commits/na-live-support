<?php

declare(strict_types=1);

namespace App\Console\Commands\Routing;

use App\Console\Concerns\ResolvesTenantOption;
use App\Domain\Routing\Capacity\AssignmentStats;
use App\Domain\Routing\Pipeline\PositionInQueue;
use App\Domain\Routing\Waiting\WaitingSets;
use Illuminate\Console\Command;

/**
 * Doc 11 FS-01 — rebuild routing state from DB truth. Step 4: the assignment counters
 * (agent_assignment_stats from tickets). Step 6 adds the waiting ZSETs and RR pointers.
 * One company at a time, named with --tenant (Doc 01 T-05, binding 4 of 4). After a loss of
 * Redis it is run once for each company.
 */
final class RoutingRebuild extends Command
{
    use ResolvesTenantOption;

    protected $signature = 'routing:rebuild {--tenant= : The company whose routing state to rebuild}';

    protected $description = 'Doc 11 FS-01: rebuild agent_assignment_stats (and, from step 6, the waiting ZSETs) from database truth for one company';

    public function handle(AssignmentStats $stats, WaitingSets $waiting, PositionInQueue $position, \App\Domain\Routing\Temporary\ExpiryZset $expiry, \App\Domain\Routing\Estimator\Counters $counters, \App\Domain\Routing\Rescue\RescueTimers $rescue, \App\Domain\Routing\Rescue\HeartbeatRescue $heartbeat, \App\Support\Tenancy\TenantContext $context): int
    {
        $this->bindTenantFromOption();

        $n = $stats->rebuild();
        $this->info(sprintf('routing:rebuild — %d agent counter(s) recomputed from tickets', $n));
        // FS-01: the waiting sets REPLACED from tickets with the engine's own score; RR pointers
        // read their DB checkpoint on the next order() (a fairness restart, noted here).
        $now = $position->dbNow();   // ONE clock for the whole pass (NFR-03: a tick between two same-second tickets must not reorder them)
        $m = $waiting->rebuild(function (object $row) use ($position, $now): int {
            $pos = $position->compute($row->queue_id, ['id' => $row->id, 'priority' => $row->priority, 'reopened_count' => (int) $row->reopened_count, 'customer_id' => $row->customer_id, 'queued_at' => $row->queued_at, 'tags' => []], $now);
            $queuedAt = is_string($row->queued_at) ? (int) strtotime($row->queued_at) : time();

            return WaitingSets::score($pos['starved'], $pos['rule_score'], $queuedAt);
        });
        $this->info(sprintf('routing:rebuild — %d waiting member(s) restored from tickets; RR pointers fall back to their DB checkpoints (fairness restart noted)', $m));

        // T-07/FS-01 (step 7): the expiry ZSET REPLACED from the live temporary rows (one member per override).
        $k = $expiry->rebuild();
        $this->info(sprintf('routing:rebuild — %d temporary-membership expiry member(s) restored', $k));

        // FS-03 (step 8): corrupted estimator counters HEAL on rebuild — every bucket dropped, honest counts return.
        $h = $counters->heal((int) $now->format('U'));
        $this->info(sprintf('routing:rebuild — %d estimator bucket(s) dropped (FS-03 heal)', $h));

        // FS-01 (step 10, the step-9 carry): the rescue timers REPLACED from truth (heartbeat deadlines + open holds).
        $r = $rescue->rebuild($context->tenantId(), $heartbeat->minutes());
        $this->info(sprintf('routing:rebuild — %d rescue timer(s) restored (heartbeat deadlines + courtesy holds)', $r));

        return self::SUCCESS;
    }
}
