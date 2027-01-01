<?php

declare(strict_types=1);

namespace App\Domain\Ai\Retrieval;

use App\Domain\Ai\Orchestrator\AiOrchestrator;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * T-05/FR-10: HYBRID retrieval over kb_chunks — vector (pgvector cosine over
 * the HNSW index) + keyword (tsvector rank, 'simple' config) with the
 * language filter and Doc 01's fallback chain (customer language → tenant
 * default → en), PUBLISHED + AI-usable + retrievable only; `internal`
 * chunks serve COPILOT tasks only, never the chatbot (FR-10). When no query
 * vector is available (sidecar down, FS-02 posture; or no embeddings service
 * at all, ADR 0087) the keyword half serves alone, by ANY of the question's
 * words, and the result says so — the caller's grounding rule does
 * the rest (no citation, no answer).
 *
 * S10 step 7 (STOP-B packet, countersigned): the TABLE is a constructor fact.
 * The chatbot path is bound to the PUBLIC PARTITION `kb_chunks_public` (the
 * Doc 10 KbServiceProvider's contextual binding for ChatbotTurn) — a partition
 * cannot yield an internal row, so `includeInternal` is meaningless there and
 * no parameter on that path can widen it; Copilot keeps the parent.
 */
final class HybridRetriever
{
    /** @param literal-string $table */
    public function __construct(private readonly AiOrchestrator $orchestrator, private readonly string $table = 'kb_chunks') {}

    /**
     * @param  list<string>  $languages  the fallback chain, most specific first
     * @return array{chunks: list<array{article_ref: string, version_id: string, heading_path: string, language: string, content: string, score: float}>, degraded: bool}
     */
    public function retrieve(string $query, array $languages, bool $includeInternal = false, int $topK = 5): array
    {
        $vector = null;
        try {
            $embedded = $this->orchestrator->executeEmbeddings([$query]);
            $vector = $embedded[0] ?? null;
        } catch (Throwable) {
            $vector = null;
        }

        $builder = DB::table($this->table)
            ->where('retrievable', true)
            ->where('ai_usable', true)
            ->whereIn('language', $languages === [] ? ['en'] : $languages);

        if (! $includeInternal) {
            $builder->where('audience', 'public');
        }

        $keywordRank = "ts_rank(content_tsv, plainto_tsquery('simple', ?))";

        if ($vector !== null) {
            $literal = '['.implode(',', $vector).']';
            $builder->selectRaw(
                "article_ref, version_id, heading_path, content, language, (0.6 * COALESCE(1 - (embedding <=> ?::vector), 0) + 0.4 * {$keywordRank}) AS score",
                [$literal, $query],
            );
        } else {
            $builder->selectRaw('article_ref, version_id, heading_path, content, language, ts_rank(content_tsv, ?::tsquery) AS score', [$anyWord = $this->anyWordOf($query)])
                ->whereRaw('content_tsv @@ ?::tsquery', [$anyWord]);
        }

        /** @var list<object{article_ref: string, version_id: string, heading_path: string, content: string, language: string, score: string|float}> $rows */
        $rows = $builder->orderByDesc('score')->limit($topK * 3)->get()->all();

        // Language preference inside the chain: the most specific language
        // wins ties (the fallback chain is a net, not a steady state — R-24).
        $rank = array_flip($languages === [] ? ['en'] : $languages);
        usort($rows, static function (object $a, object $b) use ($rank): int {
            $scoreCmp = (float) $b->score <=> (float) $a->score;

            return $scoreCmp !== 0 ? $scoreCmp : (($rank[$a->language] ?? 99) <=> ($rank[$b->language] ?? 99));
        });

        $chunks = [];
        foreach (array_slice($rows, 0, $topK) as $row) {
            if ((float) $row->score <= 0.0) {
                continue;
            }
            // FR-14 (SCHEMA AMENDMENT 4, S10 step 2b): the version pin + heading path + language ride every chunk.
            $chunks[] = ['article_ref' => $row->article_ref, 'version_id' => $row->version_id, 'heading_path' => $row->heading_path, 'language' => $row->language, 'content' => $row->content, 'score' => (float) $row->score];
        }

        return ['chunks' => $chunks, 'degraded' => $vector === null];
    }

    /**
     * Beside a vector the words only sharpen the rank, so all of them at once is right. Alone, that would find nothing:
     * a question always has a word that no article has. So here one word is enough, except the little English ones
     * ("how", "the") that every article has.
     */
    private function anyWordOf(string $query): string
    {
        $words = DB::scalar(<<<'SQL'
            SELECT string_agg(plainto_tsquery('simple', lexeme)::text, ' | ')
              FROM unnest(to_tsvector('simple', ?)) WHERE ts_lexize('english_stem', lexeme) IS DISTINCT FROM '{}'
            SQL, [$query]);

        return is_string($words) ? $words : '';
    }
}
