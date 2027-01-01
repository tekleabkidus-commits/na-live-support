<?php

declare(strict_types=1);

namespace App\Domain\Reports\Registry\Families;

use App\Domain\Reports\Registry\Measure;
use App\Domain\Reports\Registry\MetricBook;

/** FR-02 AI. The resolution rate never stands alone: its companions are part of the entry (BR-05, Doc 09 R-06). */
final class Ai
{
    public const TRIAD = ['ai.resolution_rate', 'csat.ai.avg', 'ai.reopen_rate'];

    public static function write(MetricBook $book): void
    {
        $by = ['department', 'queue', 'channel', 'language', 'tag', 'priority', 'intent', 'endpoint'];

        // A conversation that the assistant solved alone never had a department, a queue, a priority or a tag. A rate cut by
        // one of them would leave out exactly the ones it counts, so these numbers are for the whole company (P15-13).
        $alone = ['company_wide'];
        $whole = ['channel', 'language', 'intent', 'endpoint'];

        $book->count('ai.contacts', 'ai', 'ai.contact', [...$by, 'ended'], splits: 'ended');
        $book->rate('ai.resolution_rate', 'ai', new Measure('ai.contact', where: ['ended' => 'resolved']), new Measure('ai.contact'), $whole, 'up', ['csat.ai.avg', 'ai.reopen_rate'], notes: $alone);
        $book->rate('ai.reopen_rate', 'ai', new Measure('ai.reopened'), new Measure('ai.resolved'), $whole, 'down', notes: $alone);
        $book->count('csat.ai.avg', 'ai', 'csat.score', ['channel', 'language'], ['by' => 'ai'], 'up', op: 'avg', unit: 'score', notes: ['channel_without_rating', ...$alone]);
        $book->count('csat.ai.count', 'ai', 'csat.score', ['channel', 'language'], ['by' => 'ai'], notes: ['channel_without_rating', ...$alone]);
        $book->rate('ai.handoff_rate', 'ai', new Measure('ai.contact', where: ['ended' => 'handoff']), new Measure('ai.contact'), $whole, 'down', notes: $alone);
        $book->count('ai.handoffs', 'ai', 'ai.handoff', [...$by, 'reason'], better: 'down', splits: 'reason');
        $book->count('ai.confidence', 'ai', 'ai.confidence', [...$by, 'step', 'result'], splits: 'step');
        $book->rate('ai.confidence_kept', 'ai', new Measure('ai.confidence', where: ['result' => 'resolved']), new Measure('ai.confidence'), [...$by, 'step'], 'up');
        $book->count('ai.confidence_claimed', 'ai', 'ai.confidence', [...$by, 'step', 'result'], op: 'avg', unit: 'percent');
        $book->count('ai.unanswered', 'ai', 'ai.unanswered', $by, better: 'down', splits: 'intent');
        $book->count('ai.cost', 'ai', 'ai.cost', [...$by, 'surface', 'task', 'provider'], better: 'down', splits: 'task', op: 'sum', unit: 'money', spend: true);
        $book->count('ai.tokens', 'ai', 'ai.tokens', [...$by, 'surface', 'task', 'provider'], splits: 'task', op: 'sum', unit: 'tokens', spend: true);
        $book->rate('ai.cost_per_resolution', 'ai', new Measure('ai.cost', 'sum'), new Measure('ai.resolved'), ['channel', 'language', 'endpoint'], 'down', notes: $alone, kind: 'ratio', unit: 'money', spend: true);
        $book->duration('ai.answer_time', 'ai', 'ai.answer_time', $by, ops: ['median', 'p90']);
        $book->count('ai.anomalies', 'ai', 'ai.anomaly', ['kind'], better: 'down', splits: 'kind', notes: ['company_wide']);
        $book->count('ai.provider_changes', 'ai', 'ai.provider_change', ['provider', 'status'], splits: 'status', notes: ['company_wide']);
    }
}
