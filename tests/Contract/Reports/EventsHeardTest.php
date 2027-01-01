<?php

declare(strict_types=1);

use App\Jobs\Reports\ReportTouchConsumer;
use App\Support\Events\ConsumerRegistry;
use App\Support\Events\EventCatalog;

/*
|--------------------------------------------------------------------------
| Doc 15 T-02, Doc 01 FR-06 — what the catalog promises to the reports, and what the reports listen to
|--------------------------------------------------------------------------
|
| The catalog names Doc15/Reporting at events that were declared long before the reports existed. An event the reports do
| not need is listed here with the reason, so that the gap between promise and code is written down and cannot grow quietly.
|
*/

const NOT_HEARD = [
    'ticket.deescalated' => 'no number counts it; the live floor reads the escalation itself',
    'ticket.bulk_completed' => 'the tickets inside a bulk action each send their own event',
    'ai.rg.flagged' => 'the mark is read from the ticket and its queue, which send their own events',
    'ai.digest.ready' => 'the feed reads the finished digest',
    'kb.article.published' => 'no number counts publications',
    'kb.retrieval.updated' => 'a search index moved; nothing that is counted changed',
    'ai.config.published' => 'no number counts settings',
    'automation.rule.changed' => 'no number counts settings',
    'automation.webhook.disabled' => 'no number counts settings',
    'customer.suppression.set' => 'opt-outs are counted from sms.optout.added',
    'sla.policy.changed' => 'a running target keeps the policy it began with',
    'field.changed' => 'no number is cut by a custom field yet',
    'macro.changed' => 'uses are counted from macro.used',
    'form.changed' => 'no number counts settings',
    'form.submitted' => 'no number counts forms',
    'rescue.auto_returned' => 'the ticket sends ticket.assigned in the same moment',
    'sms.optout.removed' => 'only new opt-outs are counted',
    'sms.broadcast.started' => 'every message of a broadcast sends its own events',
    'sms.broadcast.progress' => 'every message of a broadcast sends its own events',
    'sms.broadcast.completed' => 'every message of a broadcast sends its own events',
    'sms.broadcast.canceled' => 'every message of a broadcast sends its own events',
    'sms.cost.threshold' => 'an alarm on a sum that is counted from the messages',
];

it('hears every event the catalog promises to the reports, or says why not', function (): void {
    $promised = array_values(array_filter(EventCatalog::names(), static fn (string $name): bool => preg_grep('#^Doc15/#', EventCatalog::definition($name)['consumers']) !== []));
    $silent = array_values(array_diff($promised, ReportTouchConsumer::events()));
    $named = array_keys(NOT_HEARD);
    sort($silent);
    sort($named);

    expect($silent)->toBe($named);
});

it('is named in the catalog at every event it hears, and hangs on each of them', function (): void {
    foreach (ReportTouchConsumer::events() as $name) {
        expect(preg_grep('#^Doc15/#', EventCatalog::definition($name)['consumers']))->not->toBe([], $name)
            ->and(ConsumerRegistry::consumersFor($name))->toContain(ReportTouchConsumer::class);
    }
});
