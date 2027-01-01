<?php

declare(strict_types=1);

namespace App\Domain\Reports\Registry\Families;

use App\Domain\Reports\Registry\Dimensions;
use App\Domain\Reports\Registry\Measure;
use App\Domain\Reports\Registry\MetricBook;

/** FR-02 Agent and Team/Queue. A number without a name is for everybody; with one it needs reports.agents.individual (BR-04). */
final class People
{
    public static function write(MetricBook $book): void
    {
        $by = Dimensions::TICKET;

        // ── Agent ───────────────────────────────────────────────────────────
        $book->count('agent.handled', 'agent', 'ticket.handled', $by, notes: ['event_team']);
        $book->count('agent.resolved', 'agent', 'ticket.resolved', $by, ['by' => 'human'], 'up', notes: ['merged', 'event_team']);
        $book->rate('agent.reopen_rate', 'agent', new Measure('ticket.reopened', where: ['by' => 'human']), new Measure('ticket.resolved', where: ['by' => 'human']), $by, 'down', notes: ['merged']);
        $book->count('agent.escalated', 'agent', 'ticket.escalated', [...$by, 'path'], better: 'down');
        $book->duration('tickets.frt', 'agent', 'ticket.first_reply', $by, true, ['event_team']);
        $book->duration('agent.response_time', 'agent', 'message.response', $by, ops: ['avg', 'median', 'p90']);
        $book->duration('tickets.resolution_time', 'agent', 'ticket.resolution', $by, true, ['merged', 'reopened']);
        $book->count('csat.human.avg', 'agent', 'csat.score', $by, ['by' => 'human'], 'up', op: 'avg', unit: 'score');
        $book->count('csat.human.count', 'agent', 'csat.score', $by, ['by' => 'human']);
        $book->rate('agent.ai_assist_rate', 'agent', new Measure('copilot.sent'), new Measure('message.out', where: ['by' => 'agent']), ['department', 'queue', 'team', 'agent', 'channel', 'language'], 'none');
        $book->count('agent.ai_assists', 'agent', 'copilot.sent', ['department', 'queue', 'team', 'agent', 'channel', 'language', 'task'], splits: 'task');
        $book->count('agent.active_time', 'agent', 'agent.active', ['department', 'team', 'agent'], notes: ['activity'], op: 'sum', unit: 'seconds', privacy: 'per_agent');
        $book->rate('agent.tickets_per_active_hour', 'agent', new Measure('ticket.handled'), new Measure('agent.active', 'sum'), ['department', 'team', 'agent'], 'none', notes: ['activity'], privacy: 'per_agent', kind: 'per_hour', unit: 'ratio');
        $book->count('agent.macros_used', 'agent', 'macro.used', [...$by, 'macro'], splits: 'macro');

        // ── Team and queue ──────────────────────────────────────────────────
        $book->count('queue.volume_in', 'team', 'queue.in', Dimensions::WAITING);
        $book->count('queue.volume_out', 'team', 'queue.out', [...$by, 'reason'], splits: 'reason');
        $book->count('tickets.backlog', 'team', 'ticket.open', $by, better: 'down', notes: ['merged'], op: 'running');
        $book->count('tickets.backlog_age', 'team', 'ticket.open', [...$by, 'opened'], better: 'down', splits: 'opened', op: 'running');
        $book->rate('team.utilisation', 'team', new Measure('ticket.open', 'running'), new Measure('ticket.open', 'running'), ['department', 'team'], 'none', notes: ['capacity_now'], kind: 'load');
        $book->rate('team.balance', 'team', new Measure('ticket.open', 'running'), new Measure('ticket.open', 'running'), ['department', 'team'], 'down', kind: 'balance', unit: 'times');
        $book->count('queue.throughput', 'team', 'queue.out', $by, ['reason' => 'assigned'], 'up', unit: 'ratio', kind: 'pace');
        $book->duration('queue.wait', 'team', 'queue.wait', $by, ops: ['median', 'p90', 'avg']);
        $book->count('queue.wait.max', 'team', 'queue.wait', $by, better: 'down', op: 'max', unit: 'seconds');
        $book->count('queue.starved', 'team', 'queue.starved', Dimensions::WAITING, better: 'down');
        $book->count('queue.no_skill', 'team', 'queue.no_skill', ['department', 'queue'], better: 'down');
        $book->count('tickets.rescued', 'team', 'ticket.rescued', [...$by, 'reason'], better: 'down', splits: 'reason');
        $book->count('tickets.transferred', 'team', 'ticket.transferred', $by);
        $book->count('automation.runs', 'team', 'automation.ran', [...$by, 'rule'], splits: 'rule');
        $book->rate('tickets.merge_rate', 'team', new Measure('ticket.merged'), new Measure('ticket.created'), Dimensions::WAITING, 'none', notes: ['merged']);
    }
}
