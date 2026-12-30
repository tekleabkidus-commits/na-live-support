<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Ai\Pipeline\TicketlessSweep;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\VisitsActiveTenants;
use Illuminate\Console\Command;

/**
 * The 1-minute sweep for a customer message that was not handed over (TicketlessSweep has the
 * reasoning). One pass per invocation; the scheduler provides the cadence.
 *
 * `--dry-run` sends nothing: it prints, per company, how many messages a real run would
 * send through the door. Look at that on a live system before the first real run.
 *
 * COST OF A RUN THAT FINDS NOTHING: one indexed read on the platform connection (which
 * active companies had a customer message in the last 24 hours — conversations'
 * tenant/recency index), then two reads per such company. No write, no job, no AI call.
 */
final class ConversationsTicketlessSweep extends Command
{
    use VisitsActiveTenants;

    protected $signature = 'conversations:ticketless-sweep
        {--dry-run : only print how many messages per company would be sent through the door}
        {--limit=50 : messages of each kind per company in one run, oldest first}';

    protected $description = 'Send a customer message that was not handed over through its door again (Doc 09 FR-07/FR-13)';

    public function handle(TicketlessSweep $sweep, TenantContext $context): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $limit = (int) $this->option('limit');
        $total = 0;

        $failed = $this->visitActiveTenants(
            'ticketless sweep: tenants with a recent customer message',
            TicketlessSweep::TENANTS_WITH_RECENT_MESSAGES,
            function () use ($sweep, $context, $dryRun, $limit, &$total): void {
                $tenantId = $context->tenantId();
                $count = $sweep->sweep($limit, $dryRun);
                $total += $count;

                if ($count > 0) {
                    $this->line(sprintf('company %s: %d message(s)%s', $tenantId, $count, $dryRun ? ' would go through the door' : ' sent through the door'));
                }
            },
        );

        $this->info(sprintf('%s%d message(s) not handed over', $dryRun ? 'dry run: ' : '', $total));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
