<?php

declare(strict_types=1);

use App\Domain\Ai\Guards\FixturesOnlyEgress;
use App\Domain\Ai\Pipeline\TicketlessSweep;
use App\Domain\Ai\Providers\FakeDriver;
use App\Domain\Ai\Providers\ProviderRegistry;
use App\Domain\Ai\Providers\ProviderResponse;
use App\Domain\Org\Seeding\OrganizationSeeder;
use App\Domain\Tickets\Merge\MergeTickets;
use App\Domain\Tickets\Resolution\ResolveTicket;
use App\Domain\Tickets\Spam\SpamTicket;
use App\Domain\Tickets\Transfer\TransferTicket;
use App\Jobs\Ai\ClassifyInboundMessage;
use App\Jobs\Ai\ResumeHandoff;
use App\Jobs\OutboxConsumer;
use App\Jobs\Routing\TicketCreatedRouter;
use App\Jobs\Routing\TicketTransferredRouter;
use App\Jobs\Tickets\TicketReopenConsumer;
use App\Models\Conversation;
use App\Models\Ticket;
use App\Support\Events\ConsumerRegistry;
use App\Support\Events\EventCatalog;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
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
function returning(string $tenantId, string $past, int $secondsAgo = 300, string $body = '[FIXTURE] I am back'): array
{
    $customer = (string) Str::uuid7();
    DB::table('customers')->insert(['id' => $customer, 'tenant_id' => $tenantId, 'created_source' => 'telegram', 'language' => 'en']);
    $chat = anotherConversation($tenantId, 'returning', $customer);
    [$status, $days] = match ($past) {
        'nothing' => [null, 0], 'open' => ['open', 0], 'resolved' => ['resolved', 1], 'closed' => ['closed', 1], 'closed long ago' => ['closed', 40],
        'spam' => ['spam', 2], 'spam for good' => ['spam', 8], 'linked work only', 'merged away only' => ['closed', 1],
    };
    $other = in_array($past, ['merged away only', 'linked work only'], true) ? inboxTicketRow($tenantId, anotherConversation($tenantId, 'survivor', $customer), 'open')[0]->identifier() : null;
    $survivor = $past === 'merged away only' ? $other : null;
    $ticket = $status === null ? null : inboxTicketRow($tenantId, $chat, $status, $past === 'linked work only' ? ['linked_work' => true, 'origin_ticket_id' => $other] : [])[0]->identifier();
    $message = reopenCustomerMessage($tenantId, $chat->identifier());
    $event = reopenSeedEvent($chat, $message);
    commitFixtures();

    $platform = DB::connection('pgsql_platform');
    if ($ticket !== null) {
        $platform->update('UPDATE tickets SET merged_into = ?, resolved_at = CASE WHEN status IN (\'resolved\', \'closed\') THEN now() - make_interval(days => ?) END,
                closed_at = CASE WHEN status = \'closed\' THEN now() - make_interval(days => ?) END,
                spam_marked_at = CASE WHEN status = \'spam\' THEN now() - make_interval(days => ?) END,
                last_status_changed_at = now() - make_interval(days => ?) WHERE id = ?', [$survivor, $days + 1, $days, $days, $days, $ticket]);
    }
    $platform->update('UPDATE messages SET body = ?, created_at = now() - make_interval(secs => ?) WHERE id = ?', [$body, $secondsAgo, $message]);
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

/**
 * AI is on and says this about every message.
 *
 * @param  array<string, mixed>  $classification
 */
function returningAiSays(array $classification): FakeDriver
{
    $driver = new FakeDriver(new FixturesOnlyEgress);
    for ($i = 0; $i < 6; $i++) {
        $driver->queue(new ProviderResponse((string) json_encode($classification), 400, 50));
    }
    app(ProviderRegistry::class)->swap('fake-returning', $driver);
    config(['ai.default_routing.fast' => [['provider' => 'fake-returning', 'model' => 'm']], 'ai.default_routing.strong' => [['provider' => 'fake-returning', 'model' => 'm']]]);

    return $driver;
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

/**
 * The planned seconds of a job's tries after the event, when each of them fails: a worker stops at maxExceptions errors, if
 * the job has that number. A worker adds the time until it looks again.
 *
 * @return list<int>
 */
function returningTries(OutboxConsumer $job): array
{
    $tries = [(int) $job->delay];
    $waits = $job->backoff ?? [0];
    for ($i = 1; $i < min($job->tries, $job->maxExceptions ?? $job->tries); $i++) {
        $tries[] = $tries[$i - 1] + ($waits[$i - 1] ?? $waits[count($waits) - 1]);
    }

    return $tries;
}

/**
 * Plays these jobs second by second with a real worker: its tries and its waits count. For the first $away seconds the
 * database is away and every try fails. The looks of the two workers are the ones measured with real ones: a worker that
 * lost the database starts anew and looks after 1 second (the hand-over after 4), one that finds nothing looks after 3.
 * In second $personAt a person does something. $sweep: the sweep runs once a minute.
 *
 * @param  list<OutboxConsumer>  $jobs
 */
function returningOutage(string $tenantId, array $jobs, int $away, ?Closure $person = null, bool $sweep = false, int $personAt = 12): void
{
    $second = 0;
    Event::listen(JobProcessing::class, static function () use (&$second, $away): void {
        if ($second < $away) {
            throw new RuntimeException('the database is away');
        }
    });
    config(['queue.default' => 'database']);
    DB::table('jobs')->delete();
    array_map(dispatch(...), $jobs);
    expect(DB::table('jobs')->whereIn('queue', ['automation', 'ai'])->count())->toBe(count($jobs), 'nothing was queued: the test would prove nothing');
    $start = now()->toImmutable();
    $look = ['automation' => 0, 'ai' => 3];

    for (; $second <= 185; $second++) {
        Carbon\Carbon::setTestNow($start->addSeconds($second));
        if ($second === $personAt && $person !== null) {
            $person();
        }
        if ($sweep && $second >= $away && $second % 60 === 0 && $second > 0) {
            asPlatformWorker(static fn (): int => Artisan::call('conversations:ticketless-sweep'));
        }
        foreach (['automation' => 1, 'ai' => 4] as $queue => $restart) {
            if ($second < $look[$queue]) {
                continue;
            }
            $due = DB::table('jobs')->where('queue', $queue)->where('available_at', '<=', now()->getTimestamp())->exists();
            $look[$queue] = $second < $away ? $second + ($due ? $restart : 3) : $second;
            if ($due) {
                Artisan::call('queue:work', ['connection' => 'database', '--queue' => $queue, '--max-jobs' => $second < $away ? 1 : 0, '--stop-when-empty' => true, '--sleep' => 0, '--memory' => 1024]);
            }
        }
        bindTenant($tenantId);
    }
    Carbon\Carbon::setTestNow();
    config(['queue.default' => 'sync']);
    expect(DB::table('jobs')->whereIn('queue', ['automation', 'ai'])->count())->toBe(0);
    DB::table('jobs')->delete();
}

/** A person of the company works on the ticket. */
function returningPerson(string $did, string $ticketId, Conversation $chat): void
{
    $person = ticketActor(['tickets.view', 'tickets.status.change', 'tickets.merge', 'tickets.spam.mark', 'tickets.close', 'tickets.resolve'], 'Fixture Returning Staff');
    $ticket = Ticket::query()->findOrFail($ticketId);
    match ($did) {
        'resolved' => app(ResolveTicket::class)->resolve($ticket, $person, 'answered in the chat'),
        'spam' => app(SpamTicket::class)->mark($ticket, $person, 'Fixture reason, long enough'),
        'merged' => app(MergeTickets::class)->merge([$ticket], inboxTicketRow((string) $ticket->getAttribute('tenant_id'), anotherConversation((string) $ticket->getAttribute('tenant_id'), 'survivor', (string) $chat->customer_id))[0], $person),
    };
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

it('leaves alone: a chat with an open ticket, also one for linked work that holds the slot of the chat', function (bool $linked): void {
    $tenantId = returningCompany();
    try {
        $chat = returning($tenantId, 'resolved');
        $open = (string) Str::uuid7();
        DB::table('tickets')->insert(['id' => $open, 'tenant_id' => $tenantId, 'conversation_id' => $chat['conversation']->identifier(), 'customer_id' => $chat['conversation']->customer_id,
            'number' => random_int(1, 2_000_000_000), 'status' => 'open', 'priority' => 'normal', 'source' => 'agent', 'linked_work' => $linked]);
        DB::table('conversations')->where('id', $chat['conversation']->identifier())->update(['open_ticket_id' => $open]);
        commitFixtures();

        expect(returningSweep($tenantId))->toContain('0 message(s) not handed over')
            ->and(returningTickets($chat['conversation']))->toBe(['resolved/agent', 'open/agent']);
    } finally {
        returningDone($tenantId);
    }
})->with(['its own ticket' => false, 'linked work' => true]);

it('a decided hand-over beside an old ticket goes 3 seconds after the reopen job', function (): void {
    $tenantId = returningCompany();
    try {
        $stopped = returning($tenantId, 'resolved');
        DB::table('ai_decisions')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'surface' => 'chatbot', 'task' => 'classify_message', 'provider' => 'none', 'model' => 'none', 'layer_hashes' => '{}',
            'conversation_id' => $stopped['conversation']->identifier(), 'message_id' => $stopped['message'], 'action' => 'bypass_handoff', 'language' => 'en']);
        commitFixtures();
        Queue::fake();
        returningSweep($tenantId);

        Queue::assertPushed(TicketReopenConsumer::class, static fn (TicketReopenConsumer $job): bool => $job->delay === null);
        Queue::assertPushed(ResumeHandoff::class, static fn (ResumeHandoff $job): bool => $job->delay === 3);
    } finally {
        returningDone($tenantId);
    }
});

it('an answer of the AI stops the sweep and the hand-over; the notice "this kind of message is not supported" is no answer', function (): void {
    $tenantId = returningCompany();
    try {
        $out = static fn (array $chat, ?string $key): bool => DB::table('messages')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'conversation_id' => $chat['conversation']->identifier(), 'direction' => 'out', 'author_type' => 'ai',
            'kind' => 'text', 'body' => '[FIXTURE] sent', 'delivery_state' => 'sent', 'is_internal' => false, 'client_idempotency_key' => $key]);
        $answered = returning($tenantId, 'resolved');
        $out($answered, null);
        expect(returningSweep($tenantId))->toContain('0 message(s) not handed over')
            ->and(TicketlessSweep::stillWaits($answered['message']))->toBeFalse();

        $noticed = returning($tenantId, 'resolved');
        $out($noticed, 'unsupported:'.$noticed['message']);
        expect(TicketlessSweep::stillWaits($noticed['message']))->toBeTrue()
            ->and(returningSweep($tenantId))->toContain(': 1 message(s) sent')
            ->and(returningTickets($noticed['conversation']))->toBe(['open/agent']);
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

        $answered = returning($tenantId, 'resolved');
        DB::table('messages')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'conversation_id' => $answered['conversation']->identifier(), 'direction' => 'in', 'author_type' => 'agent', 'kind' => 'text', 'body' => '[FIXTURE] from the phone']);
        $copy = new TicketReopenConsumer($answered['event']);
        $copy->onlyIfStillWaiting = true;
        app()->call([$copy, 'handle']);
        expect(returningTickets($answered['conversation']))->toBe(['resolved/agent'], 'answered');
    } finally {
        returningDone($tenantId);
    }
});

it('AI on: an answer of the AI does not stop the reopen job, whichever of the two jobs is first', function (): void {
    $tenantId = returningCompany();
    try {
        $lost = returning($tenantId, 'resolved');
        DB::table('messages')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'conversation_id' => $lost['conversation']->identifier(), 'direction' => 'out', 'author_type' => 'ai', 'kind' => 'text',
            'body' => '[FIXTURE] the answer', 'delivery_state' => 'sent', 'is_internal' => false]);
        $copy = new TicketReopenConsumer($lost['event']);
        $copy->onlyIfStillWaiting = true;
        app()->call([$copy, 'handle']);
        expect(returningTickets($lost['conversation']))->toBe(['open/agent']);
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

it('AI on, FR-13: a message about gambling harm gets its flag and the fixed text also when the sweep opened the old ticket again', function (string $past): void {
    $tenantId = returningCompany();
    try {
        returningAiSays(['intent' => 'other', 'confidence' => 0.9, 'sentiment' => -2, 'urgency' => 3, 'spam' => 0.0, 'rg_risk' => 0.97]);
        $lost = returning($tenantId, $past, body: '[FIXTURE] I lost everything and I cannot stop gambling');

        returningSweep($tenantId, 2);

        $open = array_filter(returningTickets($lost['conversation']), static fn (string $t): bool => str_starts_with($t, 'open/') || str_starts_with($t, 'new/'));
        $texts = DB::table('messages')->where('conversation_id', $lost['conversation']->identifier())->where('direction', 'out')->pluck('body')->all();
        expect($open)->toHaveCount(1)
            ->and((bool) DB::table('customers')->where('id', $lost['conversation']->customer_id)->value('rg_flag'))->toBeTrue('the flag')
            ->and($texts)->toBe([(string) __('ai.rg.template', [], 'en')], 'the fixed text, once');
    } finally {
        returningDone($tenantId);
    }
})->with(['nothing', 'resolved', 'closed', 'closed long ago', 'spam', 'spam for good']);

it('AI on: beside the ticket that was opened again the AI does not answer', function (): void {
    $tenantId = returningCompany();
    try {
        $ai = returningAiSays(['intent' => 'other', 'confidence' => 0.9, 'sentiment' => 0, 'urgency' => 2, 'spam' => 0.0, 'rg_risk' => 0.0]);
        $lost = returning($tenantId, 'resolved');

        returningSweep($tenantId, 2);
        expect(returningTickets($lost['conversation']))->toBe(['open/agent'])
            ->and(DB::table('messages')->where('conversation_id', $lost['conversation']->identifier())->where('direction', 'out')->count())->toBe(0)
            ->and($ai->seen)->toHaveCount(1, 'one question about the message, no answer from the AI');
    } finally {
        returningDone($tenantId);
    }
});

it('FR-21: an open ticket for linked work is not the ticket of the message: the ended main ticket is opened again', function (): void {
    $tenantId = returningCompany();
    try {
        $lost = returning($tenantId, 'resolved');
        DB::table('tickets')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'conversation_id' => $lost['conversation']->identifier(), 'customer_id' => $lost['conversation']->customer_id,
            'number' => random_int(1, 2_000_000_000), 'status' => 'open', 'priority' => 'normal', 'source' => 'agent', 'linked_work' => true, 'origin_ticket_id' => $lost['ticket']]);
        commitFixtures();

        returningSweep($tenantId, 2);
        expect(returningTickets($lost['conversation']))->toBe(['open/agent', 'open/agent']);
    } finally {
        returningDone($tenantId);
    }
});

it('a consumer of an event has three tries and no wait between them; only the reopen job has its own', function (): void {
    foreach (Illuminate\Support\Arr::flatten(array_map(ConsumerRegistry::consumersFor(...), EventCatalog::names())) as $class) {
        if ($class !== TicketReopenConsumer::class) {
            $tries = returningTries(new $class('00000000-0000-7000-8000-000000000001'));
            expect(array_unique($tries))->toHaveCount(1, $class)->and($tries)->toHaveCount(3, $class);
        }
    }
});

it('BR-05: the reopen job has a try planned in the 2 seconds before every try of the hand-over: else a new ticket stands beside the one that should reopen', function (): void {
    $event = '00000000-0000-7000-8000-000000000001';
    [$reopen, $handOver] = [returningTries(new TicketReopenConsumer($event)), returningTries(new ClassifyInboundMessage($event))];

    expect($reopen[1])->toBe(0, 'one failed try is repeated at once')
        ->and($handOver)->toBe([3, 3, 3], 'the hand-over job tries again as soon as its worker looks');
    foreach ([3, 6, 9] as $at) {
        expect(array_filter($reopen, static fn (int $try): bool => $try < $at && $try >= $at - 2))->not->toBe([], "the hand-over at {$at} s");
    }
});

it('the database was away for some seconds and a person ended the ticket meanwhile: it stays ended, there is no second ticket and no text to the customer', function (string $did, int $away): void {
    $tenantId = returningCompany();
    try {
        $lost = returning($tenantId, 'open', 61);
        returningOutage($tenantId, [new TicketReopenConsumer($lost['event']), new ClassifyInboundMessage($lost['event'])], $away, static fn () => returningPerson($did, (string) $lost['ticket'], $lost['conversation']), sweep: true);

        expect(returningTickets($lost['conversation']))->toBe([['resolved' => 'resolved/agent', 'spam' => 'spam/agent', 'merged' => 'closed/agent'][$did]])
            ->and(DB::table('messages')->where('conversation_id', $lost['conversation']->identifier())->where('direction', 'out')->count())->toBe(0);
    } finally {
        returningDone($tenantId);
    }
})->with(['resolved', 'spam', 'merged'])->with([8, 11]);

it('from its second try on the reopen job asks whether the ticket ended after the message; an answer alone does not stop it, and the first try is as it was', function (): void {
    $tenantId = returningCompany();
    try {
        $answered = returning($tenantId, 'resolved', 61);
        DB::table('messages')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'conversation_id' => $answered['conversation']->identifier(),
            'direction' => 'out', 'delivery_state' => 'sent', 'author_type' => 'agent', 'kind' => 'text', 'body' => '[FIXTURE] we look at it']);
        returningOutage($tenantId, [new TicketReopenConsumer($answered['event'])], 4);
        expect(returningTickets($answered['conversation']))->toBe(['open/agent']);

        $ended = returning($tenantId, 'open', 61);
        returningOutage($tenantId, [new TicketReopenConsumer($ended['event'])], 2, static fn () => returningPerson('resolved', (string) $ended['ticket'], $ended['conversation']), personAt: 2);
        expect(returningTickets($ended['conversation']))->toBe(['resolved/agent'], 'a later try');

        $first = returning($tenantId, 'open', 61);
        returningPerson('resolved', (string) $first['ticket'], $first['conversation']);
        returningOutage($tenantId, [new TicketReopenConsumer($first['event'])], 0);
        expect(returningTickets($first['conversation']))->toBe(['open/agent'], 'the first try');
    } finally {
        returningDone($tenantId);
    }
});

it('the customer who comes back is found after an outage of the database, with one open ticket', function (string $past, array $tickets, int $away): void {
    $tenantId = returningCompany();
    try {
        $lost = returning($tenantId, $past, 61);
        returningOutage($tenantId, [new TicketReopenConsumer($lost['event']), new ClassifyInboundMessage($lost['event'])], $away, sweep: true);

        expect(returningTickets($lost['conversation']))->toBe($tickets);
    } finally {
        returningDone($tenantId);
    }
})->with('pasts')->with([5, 20, 90]);

it('a transfer that a person corrected stays where the person put the ticket, also when the first one could not be routed at once', function (): void {
    $tenantId = returningCompany();
    try {
        app(OrganizationSeeder::class)->seed();
        [$first, $second] = DB::table('departments')->whereIn('slug', ['payments', 'general'])->orderByDesc('slug')->pluck('id')->map(static fn (mixed $id): string => (string) $id)->all();
        $chat = returning($tenantId, 'open', 61);
        $person = ticketActor(['tickets.view', 'tickets.department.change'], 'Fixture Returning Mover');
        $move = static function (string $to) use ($tenantId, $chat, $person): TicketTransferredRouter {
            app(TransferTicket::class)->transfer(Ticket::query()->findOrFail($chat['ticket']), $to, $person);

            return new TicketTransferredRouter(inboxSeedEvent('ticket.transferred', ['tenant_id' => $tenantId, 'ticket_id' => $chat['ticket'], 'new_department_id' => $to]));
        };
        returningOutage($tenantId, [$move($first)], 4, static function () use ($move, $second): void {
            dispatch($move($second));
        });

        $ticket = DB::table('tickets')->where('id', $chat['ticket'])->first(['department_id', 'queue_id']);
        expect($ticket?->department_id)->toBe($second)
            ->and(DB::table('queues')->where('id', $ticket?->queue_id)->value('department_id'))->toBe($second, 'the queue');
    } finally {
        returningDone($tenantId);
    }
});
