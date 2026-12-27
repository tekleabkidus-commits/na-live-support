<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Ai\Copilot\TicketSummaryEmbedder;
use App\Support\Tenancy\VisitsActiveTenants;
use Illuminate\Console\Command;

/**
 * Doc 09 T-05 (S09 step 10): the NIGHTLY resolved-ticket summary embedding
 * behind FR-14's similar-tickets section. Per tenant, within tenant
 * context (the TelegramWindowSweep shape), bounded per run.
 */
final class AiEmbedTicketSummaries extends Command
{
    use VisitsActiveTenants;

    protected $signature = 'ai:embed-ticket-summaries {--limit=200 : tickets per tenant per run}';

    protected $description = 'Summarize + embed resolved tickets for Copilot similar-tickets retrieval (Doc 09 T-05)';

    public function handle(): int
    {
        $limit = max(1, (int) $this->option('limit'));

        $totals = ['embedded' => 0, 'skipped' => 0];
        $failed = $this->visitActiveTenants(
            'Doc 09 T-05 nightly embedding: tenants with resolved tickets',
            "SELECT tenant_id FROM tickets WHERE status IN ('resolved', 'closed')",
            function () use ($limit, &$totals): void {
                $counts = app(TicketSummaryEmbedder::class)->run($limit);
                $totals['embedded'] += $counts['embedded'];
                $totals['skipped'] += $counts['skipped'];
            },
        );

        $this->info(sprintf('ai:embed-ticket-summaries: %d embedded, %d skipped (T-05 nightly)', $totals['embedded'], $totals['skipped']));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
