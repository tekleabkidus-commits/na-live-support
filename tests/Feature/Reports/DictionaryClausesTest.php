<?php

declare(strict_types=1);

use App\Domain\Reports\Query\FormulaCard;
use App\Domain\Reports\Registry\MetricRegistry;

/*
 | Doc 15 FR-01, FR-02, FR-03, EC-04 — sentences of the document that one list answers: what each family must hold, and what
 | the disclosure of a number must say.
 */

it('holds every number that FR-02 names, family by family (FR-02)', function (string $family, array $keys): void {
    $has = array_map(static fn ($metric): string => $metric->key, app(MetricRegistry::class)->family($family));
    expect(array_values(array_diff($keys, $has)))->toBe([]);
})->with([
    'agent' => ['agent', ['agent.handled', 'agent.resolved', 'agent.reopen_rate', 'agent.escalated', 'tickets.frt.median', 'tickets.frt_bh.median', 'agent.response_time.avg', 'tickets.resolution_time.median', 'tickets.resolution_time_bh.median', 'csat.human.avg', 'csat.human.count', 'agent.ai_assist_rate', 'agent.active_time', 'agent.tickets_per_active_hour']],
    'team' => ['team', ['queue.volume_in', 'queue.volume_out', 'tickets.backlog', 'tickets.backlog_age', 'team.utilisation', 'team.balance', 'queue.throughput', 'queue.wait.median', 'queue.wait.p90']],
    'customer' => ['customer', ['tickets.created', 'tickets.closed', 'customers.repeat_rate', 'customers.intents', 'csat.distribution', 'kb.deflection_rate']],
    'ai' => ['ai', ['ai.resolution_rate', 'ai.handoff_rate', 'ai.handoffs', 'ai.reopen_rate', 'csat.ai.avg', 'ai.confidence', 'ai.confidence_kept', 'ai.unanswered', 'ai.cost_per_resolution']],
    'telegram' => ['telegram', ['telegram.messages_in', 'telegram.messages_out', 'telegram.delivery_rate', 'telegram.failures', 'telegram.media', 'telegram.active_chats', 'telegram.line_availability', 'telegram.windows_expired', 'telegram.reengagement_rate', 'telegram.windows_calibrated']],
    'live chat' => ['livechat', ['livechat.loads', 'livechat.opens', 'livechat.chats_started', 'livechat.ai_resolved', 'livechat.handoffs', 'livechat.wait_kept', 'livechat.error_rate', 'livechat.proactive_rate']],
    'sms' => ['sms', ['sms.sent', 'sms.delivered', 'sms.undelivered', 'sms.expired', 'sms.cost', 'sms.optout_rate', 'sms.skipped', 'sms.receipt_time.median', 'sms.receipts_missing']],
    'sla' => ['sla', ['sla.attainment', 'sla.breaches', 'sla.time_to_breach.median', 'sla.time_to_breach.p90', 'sla.pause_time', 'sla.pause_share', 'sla.save_rate']],
]);

it('says at every number that can be cut by team whose team that is: the one of that day (EC-04)', function (): void {
    $card = app(FormulaCard::class);
    $silent = [];
    foreach (app(MetricRegistry::class)->all() as $metric) {
        $says = array_values(array_filter($card->of($metric)['notes'], static fn (string $note): bool => $note === __('reports.note.event_team')));
        if (count($says) !== ($metric->allows('team') && ! $metric->live() ? 1 : (in_array('event_team', $metric->notes, true) ? 1 : 0))) {
            $silent[] = $metric->key;
        }
    }
    expect($silent)->toBe([])->and(app(MetricRegistry::class)->get('tickets.backlog')->allows('team'))->toBeTrue();
});

it('does not answer 0 for a person or a team where nobody holds the work yet (FR-01, FR-07)', function (string $key): void {
    $metric = app(MetricRegistry::class)->get($key);
    expect($metric->allows('agent'))->toBeFalse()->and($metric->allows('team'))->toBeFalse()->and($metric->allows('queue'))->toBeTrue();
})->with(['tickets.created', 'queue.volume_in', 'queue.starved', 'tickets.merge_rate']);
