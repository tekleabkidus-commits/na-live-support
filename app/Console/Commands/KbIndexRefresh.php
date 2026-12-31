<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Ai\Orchestrator\AiOrchestrator;
use App\Jobs\Kb\RefreshKbIndex;
use App\Support\Tenancy\VisitsActiveTenants;
use Illuminate\Console\Command;

/** Doc 10 FS-01 / ADR 0087: asks for the articles that wait for the index. The work is RefreshKbIndex's, in the queue. */
final class KbIndexRefresh extends Command
{
    use VisitsActiveTenants;

    protected $signature = 'kb:index-refresh';

    protected $description = 'Index the published articles that an outage left waiting, or that have no vectors yet (Doc 10 FS-01, ADR 0087)';

    public function handle(AiOrchestrator $orchestrator): int
    {
        $asked = 0;
        $failed = $this->visitActiveTenants(
            'Doc 10 FS-01 index refresh: tenants with a published article',
            "SELECT DISTINCT tenant_id FROM kb_article_variants WHERE status = 'published'",
            function () use ($orchestrator, &$asked): void {
                if (RefreshKbIndex::waiting($orchestrator->embeddingsConfigured()) !== []) {
                    RefreshKbIndex::dispatch();
                    $asked++;
                }
            },
        );
        $this->info(sprintf('kb:index-refresh: %d company(ies) have articles to index', $asked));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
