<?php

declare(strict_types=1);

namespace App\Domain\Reports\Sources;

use App\Domain\Reports\Store\Fact;
use Illuminate\Support\Facades\DB;

/** A customer's vote on an article; the latest one counts (Doc 10 EC-10), notes by staff are no votes. */
final class ArticleVoteFacts implements FactSource
{
    public const TYPE = 'kb_feedback';

    public function type(): string
    {
        return self::TYPE;
    }

    public function allIdsSql(): string
    {
        return 'SELECT id::text FROM kb_feedback WHERE tenant_id = ? AND visitor_hash IS NOT NULL';
    }

    public function within(): string
    {
        return ' AND created_at < ?::timestamptz AND created_at >= ?::timestamptz';
    }

    public function facts(string $sourceId): array
    {
        /** @var object{article_id: string, score: int|string, source: string, us: int|string}|null $row */
        $row = DB::selectOne('SELECT article_id, score, source, '.EventTime::us('updated_at').' AS us FROM kb_feedback WHERE id = ? AND visitor_hash IS NOT NULL', [$sourceId]);

        return $row === null || (int) $row->score === 0 ? [] : [new Fact('kb.vote', (int) $row->us, dims: ['article' => $row->article_id, 'helpful' => (int) $row->score > 0, 'surface' => $row->source])];
    }
}
