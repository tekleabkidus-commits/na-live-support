<?php

declare(strict_types=1);

use App\Jobs\Ai\ClassifyInboundMessage;
use App\Jobs\Ai\ResumeHandoff;
use App\Jobs\Routing\TicketCreatedRouter;
use App\Jobs\Tickets\TicketReopenConsumer;
use App\Models\Conversation;
use App\Support\Events\ConsumerRegistry;
use App\Support\Events\EventCatalog;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
| Doc 06 FR-08/FR-10/BR-05, Doc 09 FR-07 — a customer comes back to a chat that had a ticket before.
| Two jobs look at the message: one opens the old ticket again or makes its successor, the other one, 3 seconds later,
| hands over when no ticket is open. When both are lost, the sweep sends both again.
*/

/**
 * The customer comes back to a chat with this past. The application may not write the times of a ticket, so the fixtures
 * are committed and the platform connection dates them.
 *
 * @return array{conversation: Conversation, message: string, event: string, ticket: ?string}
 */
function returning(string $tenantId, string $past, int $secondsAgo = 300): array
{
    $customer = (string) Str::uuid7();
    DB::table('customers')->insert(['id' => $customer, 'tenant_id' => $tenantId, 'created_source' => 'telegram', 'language' => 'en']);
    $chat = anotherConversation($tenantId, 'returning', $customer);
    [$status, $days] = match ($past) {
        'nothing' => [null, 0], 'resolved' => ['resolved', 1], 'closed' => ['closed', 1], 'closed long ago' => ['closed', 40],
        'spam' => ['spam', 2], 'spam for good' => ['spam', 8], 'linked work only', 'merged away only' => ['closed', 1],
    };
    $survivor = $past === 'merged away only' ? inboxTicketRow($tenantId, anotherConversation($tenantId, 'survivor', $customer), 'open')[0]->identifier() : null;
    $ticket = $status === null ? null : inboxTicketRow($tenantId, $chat, $status, $past === 'linked work only' ? ['linked_work' => true] : [])[0]->identifier();
    $message = reopenCustomerMessage($tenantId, $chat->identifier());
    $event = reopenSeedEvent($chat, $message);
    commitFixtures();

    $platform = DB::connection('pgsql_platform');
    if ($ticket !== null) {
        $platform->update('UPDATE tickets SET merged_into = ?, resolved_at = CASE WHEN status <> \'spam\' THEN now() - make_interval(days => ?) END,
                closed_at = CASE WHEN status = \'closed\' THEN now() - make_interval(days => ?) END,
                spam_marked_at = CASE WHEN status = \'spam\' THEN now() - make_interval(days => ?) END,
                last_status_changed_at = now() - make_interval(days => ?) WHERE id = ?', [$survivor, $days + 1, $days, $days, $days, $ticket]);
    }
    $platform->update('UPDATE messages SET body = \'[FIXTURE] I am back\', created_at = now() - make_interval(secs => ?) WHERE id = ?', [$secondsAgo, $message]);
    $platform->update('UPDATE conversations SET last_customer_message_at = now() - make_interval(secs => ?) WHERE id = ?', [$secondsAgo, $chat->identifier()]);

    return ['conversation' => $chat->refresh(), 'message' => $message, 'event' => $event, 'ticket' => $ticket];
}

/** @return list<string> status/source of the chat's tickets, the oldest first */
function returningTickets(Conversation $chat): array
{
    return DB::table('tickets')->where('conversation_id', $chat->identifier())->orderBy('created_at')->orderBy('id')->get()
        ->map(static fn (object $t): string => $t->status.'/'.$t->source)->all();
}

function returningSweep(string $tenantId, int $times = 1): string
{
    $said = '';
    for ($i = 0; $i < $times; $i++) {
        Cache::flush(); // no rest: the second run really sends again
        asPlatformWorker(static fn (): int => Artisan::call('conversations:ticketless-sweep'));
        $said .= Artisan::output();
        bindTenant($tenantId);
    }

    return $said;
}

function returningCompany(): string
{
    $tenant = activateTenant(createTenant());
    bindTenant($tenant);
    Cache::flush();
    registerFakeChannel();
    switchAiOff();

    return $tenant->identifier();
}

function returningDone(string $tenantId): void
{
    if (DB::connection('pgsql')->transactionLevel() > 0) {
        DB::connection('pgsql')->rollBack();
    }
    cleanupTenants([$tenantId]);
}

/** The two jobs of the event, in their usual order. */
function returningJobs(string $eventId): void
{
    app()->call([new TicketReopenConsumer($eventId), 'handle']);
    app()->call([new ClassifyInboundMessage($eventId), 'handle']);
}

dataset('pasts', [
    'no ticket' => ['nothing', ['new/ai_handoff']],
    'resolved' => ['resolved', ['open/agent']],
    'closed inside the window' => ['closed', ['open/agent']],
    'closed long ago' => ['closed long ago', ['closed/agent', 'new/automation']],
    'spam that can still be unmarked' => ['spam', ['spam/agent', 'new/ai_handoff']],
    'spam for good' => ['spam for good', ['spam/agent', 'new/automation']],
    'only linked work' => ['linked work only', ['closed/agent', 'new/ai_handoff']],
    'only a ticket that was merged away' => ['merged away only', ['closed/agent', 'new/ai_handoff']],
]);

it('AI off: a customer comes back and both jobs were lost: the sweep brings the message to a person, the same way as without the loss, and once', function (string $past, array $tickets): void {
    $tenantId = returningCompany();
    try {
        $usual = returning($tenantId, $past);
        returningJobs($usual['event']);
        expect(returningTickets($usual['conversation']))->toBe($tickets, 'the way without a loss');

        $lost = returning($tenantId, $past);
        expect(returningSweep($tenantId))->toContain(': 1 message(s) sent');
        expect(returningTickets($lost['conversation']))->toBe($tickets, 'the way of the sweep');

        // Again: the sweep, and the lost jobs that come back late.
        expect(returningSweep($tenantId, 2))->not->toContain('sent through the door');
        returningJobs($lost['event']);
        expect(returningTickets($lost['conversation']))->toBe($tickets, 'a second time');
    } finally {
        returningDone($tenantId);
    }
})->with('pasts');

it('a ticket that ended after the message is not touched: a person had it', function (string $status): void {
    $tenantId = returningCompany();
    try {
        $seen = returning($tenantId, $status, secondsAgo: 3600);
        DB::connection('pgsql_platform')->update("UPDATE tickets SET resolved_at = CASE WHEN status <> 'spam' THEN now() - interval '30 minutes' END, closed_at = CASE WHEN status = 'closed' THEN now() END,
            spam_marked_at = CASE WHEN status = 'spam' THEN now() - interval '30 minutes' END WHERE id = ?", [$seen['ticket']]);

        expect(returningSweep($tenantId))->toContain('0 message(s) not handed over')
            ->and(returningTickets($seen['conversation']))->toBe([$status.'/agent']);
    } finally {
        returningDone($tenantId);
    }
})->with(['resolved', 'closed', 'spam']);

it('a ticket that was resolved before the message and closed by the clock after it does not hide the message', function (): void {
    $tenantId = returningCompany();
    try {
        $lost = returning($tenantId, 'closed', secondsAgo: 3600);
        DB::connection('pgsql_platform')->update("UPDATE tickets SET resolved_at = now() - interval '2 hours', closed_at = now() WHERE id = ?", [$lost['ticket']]);

        returningSweep($tenantId, 2);
        expect(returningTickets($lost['conversation']))->toBe(['open/agent']);
    } finally {
        returningDone($tenantId);
    }
});

it('a ticket that was closed without a resolve counts from its close', function (string $closed, array $tickets): void {
    $tenantId = returningCompany();
    try {
        $chat = returning($tenantId, 'closed', secondsAgo: 3600);
        DB::connection('pgsql_platform')->update('UPDATE tickets SET resolved_at = NULL, closed_at = now() - CAST(? AS interval) WHERE id = ?', [$closed, $chat['ticket']]);

        returningSweep($tenantId, 2);
        expect(returningTickets($chat['conversation']))->toBe($tickets);
    } finally {
        returningDone($tenantId);
    }
})->with([
    'before the message' => ['2 hours', ['open/agent']],
    'after the message' => ['30 minutes', ['closed/agent']],
]);

it('leaves alone: an answer after the message, a blocked customer, a quarantined message, a message under 60 seconds and one over 24 hours', function (): void {
    $tenantId = returningCompany();
    try {
        $chats = array_map(static fn (int $age): array => returning($tenantId, 'resolved', $age), ['answered' => 300, 'blocked' => 300, 'quarantined' => 300, 'fresh' => 20, 'old' => 25 * 3600]);
        DB::table('messages')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'conversation_id' => $chats['answered']['conversation']->identifier(), 'direction' => 'in', 'author_type' => 'agent', 'kind' => 'text', 'body' => '[FIXTURE] from the phone']);
        DB::table('customers')->where('id', $chats['blocked']['conversation']->customer_id)->update(['blocked' => true]);
        commitFixtures();
        DB::connection('pgsql_platform')->update('UPDATE messages SET quarantined = true WHERE id = ?', [$chats['quarantined']['message']]);

        expect(returningSweep($tenantId))->toContain('0 message(s) not handed over');
        foreach ($chats as $name => $chat) {
            expect(returningTickets($chat['conversation']))->toBe(['resolved/agent'], $name);
        }
    } finally {
        returningDone($tenantId);
    }
});

it('the two jobs go apart, as the relay sends them: when the first one is lost or fails for good, the second one still hands over', function (): void {
    $tenantId = returningCompany();
    try {
        $lost = returning($tenantId, 'resolved');
        Queue::fake();
        returningSweep($tenantId);

        Queue::assertPushed(TicketReopenConsumer::class, static fn (TicketReopenConsumer $job): bool => $job->eventId === $lost['event'] && $job->tenantId === $tenantId && $job->onlyIfStillWaiting && $job->queue === 'automation' && $job->delay === null && $job->chained === []);
        Queue::assertPushed(ClassifyInboundMessage::class, static fn (ClassifyInboundMessage $job): bool => $job->eventId === $lost['event'] && $job->tenantId === $tenantId && $job->onlyIfStillWaiting && $job->queue === 'ai' && $job->delay === 3);

        // Only the second one arrives.
        $second = new ClassifyInboundMessage($lost['event']);
        $second->onlyIfStillWaiting = true;
        app()->call([$second, 'handle']);
        expect(returningTickets($lost['conversation']))->toBe(['resolved/agent', 'new/ai_handoff']);
    } finally {
        returningDone($tenantId);
    }
});

it('the copy of the sweep looks again: a ticket or an answer that came in between stops it', function (): void {
    $tenantId = returningCompany();
    try {
        $lost = returning($tenantId, 'resolved');
        DB::connection('pgsql_platform')->update('UPDATE tickets SET resolved_at = now() WHERE id = ?', [$lost['ticket']]); // reopened and resolved again meanwhile
        $copy = new TicketReopenConsumer($lost['event']);
        $copy->onlyIfStillWaiting = true;
        app()->call([$copy, 'handle']);
        expect(returningTickets($lost['conversation']))->toBe(['resolved/agent']);
    } finally {
        returningDone($tenantId);
    }
});

it('a hand-over that was decided and stopped half-way is carried out beside an old ticket too, once', function (string $past, array $tickets): void {
    $tenantId = returningCompany();
    try {
        $stopped = returning($tenantId, $past);
        $decision = (string) Str::uuid7();
        DB::table('ai_decisions')->insert(['id' => $decision, 'tenant_id' => $tenantId, 'surface' => 'chatbot', 'task' => 'classify_message', 'provider' => 'none', 'model' => 'none', 'layer_hashes' => '{}',
            'conversation_id' => $stopped['conversation']->identifier(), 'message_id' => $stopped['message'], 'action' => 'bypass_handoff', 'error_category' => 'provider_error', 'language' => 'en']);
        commitFixtures();

        returningSweep($tenantId, 2);
        app()->call([new ResumeHandoff($decision), 'handle']);
        expect(returningTickets($stopped['conversation']))->toBe($tickets);
    } finally {
        returningDone($tenantId);
    }
})->with('pasts');

it('N-11: the reopened ticket of a gambling-help case is still in its queue', function (): void {
    $tenantId = returningCompany();
    try {
        departmentFixture('Fixture Care', isRg: true);
        $rgQueue = (string) DB::table('queues')->where('is_rg', true)->value('id');
        $lost = returning($tenantId, 'resolved');
        DB::connection('pgsql_platform')->update('UPDATE tickets SET queue_id = ?, department_id = (SELECT department_id FROM queues WHERE id = ?) WHERE id = ?', [$rgQueue, $rgQueue, $lost['ticket']]);

        returningSweep($tenantId, 2);
        $tickets = DB::table('tickets')->where('conversation_id', $lost['conversation']->identifier())->get(['status', 'queue_id'])->all();
        expect($tickets)->toHaveCount(1)->and($tickets[0]->status)->toBe('open')->and($tickets[0]->queue_id)->toBe($rgQueue);
    } finally {
        returningDone($tenantId);
    }
});

it('N-11: a gambling-help decision that stopped half-way opens its own ticket in its queue beside an old one, and the old one stays ended', function (string $past): void {
    $tenantId = returningCompany();
    try {
        departmentFixture('Fixture Care', isRg: true);
        $rgQueue = (string) DB::table('queues')->where('is_rg', true)->value('id');
        $stopped = returning($tenantId, $past);
        DB::table('ai_decisions')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'surface' => 'chatbot', 'task' => 'classify_message', 'provider' => 'fake', 'model' => 'fake', 'layer_hashes' => '{}',
            'conversation_id' => $stopped['conversation']->identifier(), 'message_id' => $stopped['message'], 'action' => 'rg_override', 'rg_risk' => 0.95, 'language' => 'en']);
        commitFixtures();

        returningSweep($tenantId, 2);
        app()->call([new TicketCreatedRouter(relayOutboxRow('ticket.created')), 'handle']);
        $tickets = DB::table('tickets')->where('conversation_id', $stopped['conversation']->identifier())->orderBy('created_at')->get(['status', 'queue_id'])->all();
        expect($tickets)->toHaveCount(2)
            ->and($tickets[0]->status)->toBe($past)
            ->and($tickets[1]->status)->toBe('new')
            ->and($tickets[1]->queue_id)->toBe($rgQueue);
    } finally {
        returningDone($tenantId);
    }
})->with(['resolved', 'closed', 'spam']);

it('a consumer of an event waits between its tries: a short outage of the database does not use them up', function (): void {
    foreach (Illuminate\Support\Arr::flatten(array_map(ConsumerRegistry::consumersFor(...), EventCatalog::names())) as $class) {
        $job = new $class('00000000-0000-7000-8000-000000000001');
        expect($job->tries)->toBe(3, $class)->and($job->backoff)->toHaveCount(2, $class)
            ->and($job->backoff[0])->toBeGreaterThan(0, $class)->and(array_sum($job->backoff))->toBeGreaterThan(30, $class);
    }
});

it('BR-05: no try of the reopen job comes later than the same try of the hand-over: else a new ticket stands beside the one that should reopen', function (): void {
    $event = '00000000-0000-7000-8000-000000000001';
    $reopen = new TicketReopenConsumer($event);
    $handOver = new ClassifyInboundMessage($event);
    $tries = static function (TicketReopenConsumer|ClassifyInboundMessage $job): array {
        [$second, $third] = method_exists($job, 'backoff') ? $job->backoff() : $job->backoff;
        $first = (int) $job->delay;

        return [$first, $first + $second, $first + $second + $third];
    };

    foreach (array_map(null, $tries($reopen), $tries($handOver)) as $try => [$first, $second]) {
        expect($first)->toBeLessThan($second, 'try '.($try + 1));
    }
});
