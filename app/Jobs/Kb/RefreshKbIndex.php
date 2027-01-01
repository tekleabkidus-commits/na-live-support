<?php

declare(strict_types=1);

namespace App\Jobs\Kb;

use App\Domain\Ai\Orchestrator\AiOrchestrator;
use App\Domain\Kb\Publish\PublishPipeline;
use App\Support\Tenancy\TenantAware;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * What of one company's published articles is not in the index as it should be, a few at a time (Doc 10 FS-01 "retry
 * drains on recovery", ADR 0087): an article that an outage left `pending`, and one that serves by its words only
 * although there is an embeddings service now.
 *
 * One try. It ends at the first article that cannot be indexed, because the next one would meet the same service;
 * the next run (kb:index-refresh) asks again.
 */
final class RefreshKbIndex implements ShouldQueue
{
    use Queueable, TenantAware {
        middleware as tenantMiddleware;
    }

    public const AT_ONCE = 20;

    /** No new article after this time: Redis gives a job that runs for 90 seconds to a second worker. */
    private const SECONDS = 45;

    public int $tries = 1;

    public function __construct()
    {
        $this->captureTenant();
        $this->onQueue('ai-background');
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [...$this->tenantMiddleware(), (new WithoutOverlapping('t:'.($this->tenantId ?? 'unbound').':kb-index-refresh'))->dontRelease()->expireAfter(600)];
    }

    public function handle(PublishPipeline $pipeline, AiOrchestrator $orchestrator): void
    {
        $end = hrtime(true) + self::SECONDS * 1_000_000_000;
        foreach (self::waiting($orchestrator->embeddingsConfigured()) as $variant) {
            if (hrtime(true) > $end) {
                return;
            }
            try {
                $pipeline->index($variant->id, $variant->current_version_id);
            } catch (Throwable $e) {
                // To the end of the line: an article that always fails must not stand before the others every hour.
                DB::table('kb_article_variants')->where('id', $variant->id)->update(['updated_at' => DB::raw('clock_timestamp()')]);
                Log::warning('kb.index.refresh_stopped', ['variant_id' => $variant->id, 'error' => $e->getMessage()]);

                return;
            }
        }
    }

    /**
     * `pending` for a quarter of an hour: the publish event's own job and its tries come first.
     *
     * @return list<object{id: string, current_version_id: string}>
     */
    public static function waiting(bool $withVectors): array
    {
        /** @var list<object{id: string, current_version_id: string}> $rows */
        $rows = DB::select(
            <<<'SQL'
                SELECT v.id, v.current_version_id
                  FROM kb_article_variants v JOIN kb_articles a ON a.id = v.article_id
                 WHERE v.status = 'published' AND v.current_version_id IS NOT NULL AND a.deleted_at IS NULL
                   AND ((v.index_status = 'pending' AND v.updated_at < clock_timestamp() - interval '15 minutes')
                        OR (? AND v.index_status = 'current' AND EXISTS (
                             SELECT 1 FROM kb_chunks c WHERE c.variant_id = v.id AND c.retrievable AND c.embedding IS NULL)))
                 ORDER BY v.updated_at LIMIT ?
                SQL,
            [$withVectors, self::AT_ONCE],
        );

        return $rows;
    }
}
