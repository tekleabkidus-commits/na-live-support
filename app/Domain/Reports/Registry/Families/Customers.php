<?php

declare(strict_types=1);

namespace App\Domain\Reports\Registry\Families;

use App\Domain\Reports\Registry\Dimensions;
use App\Domain\Reports\Registry\Measure;
use App\Domain\Reports\Registry\MetricBook;

/** FR-02 Customer: what people came for, whether they had to come again, and what they thought of it. */
final class Customers
{
    public static function write(MetricBook $book): void
    {
        $by = Dimensions::TICKET;

        $book->count('tickets.created', 'customer', 'ticket.created', [...Dimensions::WAITING, 'source'], splits: 'source', notes: ['merged_contact']);
        $book->count('tickets.closed', 'customer', 'ticket.closed', $by, notes: ['merged']);
        $book->count('tickets.resolved', 'customer', 'ticket.resolved', [...$by, 'by'], better: 'up', splits: 'by', notes: ['merged']);
        $book->rate('customers.repeat_rate', 'customer', new Measure('customer.repeat'), new Measure('ticket.resolved'), $by, 'down', notes: ['merged']);
        $book->count('customers.repeats', 'customer', 'customer.repeat', [...$by, 'kind'], better: 'down', splits: 'kind');
        $book->count('customers.intents', 'customer', 'customer.intent', ['department', 'queue', 'channel', 'language', 'tag', 'priority', 'intent', 'endpoint'], splits: 'intent');
        $book->count('csat.distribution', 'customer', 'csat.score', [...$by, 'score', 'by'], splits: 'score');
        $book->count('csat.avg', 'customer', 'csat.score', [...$by, 'by'], better: 'up', op: 'avg', unit: 'score');
        $book->rate('csat.answer_rate', 'customer', new Measure('csat.score'), new Measure('csat.sent'), [...$by, 'by'], 'up');
        $book->rate('kb.deflection_rate', 'customer', new Measure('kb.self_service', where: ['ticket' => false]), new Measure('kb.self_service'), ['channel', 'language', 'article', 'how', 'endpoint'], 'up', notes: ['company_wide']);
        $book->count('kb.deflected', 'customer', 'kb.self_service', ['channel', 'language', 'article', 'how', 'endpoint'], ['ticket' => false], 'up', splits: 'article', notes: ['company_wide']);
        $book->count('kb.views', 'customer', 'kb.viewed', ['article', 'surface', 'channel'], splits: 'surface', notes: ['company_wide']);
        $book->count('kb.inserts', 'customer', 'kb.inserted', ['article'], splits: 'article', notes: ['company_wide']);
        $book->rate('kb.helpful_rate', 'customer', new Measure('kb.vote', where: ['helpful' => true]), new Measure('kb.vote'), ['article', 'surface'], 'up', notes: ['company_wide']);
        $book->count('kb.vote_anomalies', 'customer', 'kb.vote_anomaly', ['article'], better: 'down', notes: ['company_wide']);
        $book->count('customers.new', 'customer', 'customer.created', ['source'], splits: 'source', notes: ['company_wide']);
        $book->count('customers.merged', 'customer', 'customer.merged', [], notes: ['company_wide']);
    }
}
