<?php

declare(strict_types=1);

use App\Domain\Conversations\Outbound\DeliveryState;
use App\Domain\Conversations\Outbound\DeliveryStateMachine;
use App\Domain\Inbox\ReadModels\ListProjector;
use App\Domain\Inbox\ReadModels\TicketListItems;
use App\Domain\Inbox\Views\SavedViews;
use App\Domain\Tickets\Transitions\TicketStatus;
use App\Domain\Tickets\Transitions\TicketTransitionService;
use App\Domain\Tickets\Transitions\TransitionContext;
use App\Jobs\Inbox\ListProjectorConsumer;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Events\ConsumerRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| Doc 07 FR-09/FR-26, Doc 04 FR-13 — the agent learns that a reply did not go out
|--------------------------------------------------------------------------
| The red mark was only on the message, inside the conversation. An agent who sent the reply and
| left ("send and resolve") never saw it. Now: a bell for the person who wrote it, and a mark on
| the ticket's row in every list.
|
| Every step below is the real one: the state machine changes the row and publishes the event,
| and the event reaches the projector only through the ConsumerRegistry.
*/

/** A reply waiting to be sent, written now. @param array<string, mixed> $attributes */
function waitingReply(Conversation $conversation, ?User $author, array $attributes = []): Message
{
    $id = (string) Str::uuid7();
    DB::table('messages')->insert(array_merge([
        'id' => $id, 'tenant_id' => $conversation->getAttribute('tenant_id'), 'conversation_id' => $conversation->identifier(),
        'direction' => 'out', 'author_type' => 'agent', 'author_id' => $author?->identifier(),
        'kind' => 'text', 'body' => 'fixture reply', 'is_internal' => false, 'delivery_state' => 'queued',
    ], $attributes));

    return Message::query()->findOrFail($id);
}

/** Deliver the newest event of this name as the relay would: only to consumers the registry names. */
function deliverToInbox(string $event): string
{
    $eventId = relayOutboxRow($event);
    if (in_array(ListProjectorConsumer::class, ConsumerRegistry::consumersFor($event), true)) {
        runListProjector($eventId);
    }

    return $eventId;
}

function failReply(Message $message): string
{
    $machine = app(DeliveryStateMachine::class);
    $machine->transition($message, DeliveryState::Sending);
    $machine->transition($message, DeliveryState::FailedFinal, ['reason' => 'blocked_by_user', 'attempts' => 1, 'failed_at' => '2026-01-01T00:00:00+00:00'], 'blocked_by_user');

    return deliverToInbox('message.failed');
}

function retryReply(Message $message): void
{
    app(DeliveryStateMachine::class)->transition($message, DeliveryState::Queued, []);
    deliverToInbox('message.queued');
}

/** A newer reply, and the event ComposeOutbound publishes with it. @param array<string, mixed> $attributes */
function newerReply(Conversation $conversation, ?User $author, array $attributes = []): Message
{
    $message = waitingReply($conversation, $author, $attributes);
    DB::transaction(fn () => app(App\Support\Events\EventPublisher::class)->publish('message.queued', [
        'tenant_id' => $conversation->getAttribute('tenant_id'), 'message_id' => $message->identifier(), 'conversation_id' => $conversation->identifier(),
    ]));
    deliverToInbox('message.queued');

    return $message;
}

/** @return list<object{user_id: string, ticket_id: string}> */
function failedReplyBells(): array
{
    return DB::table('inbox_notifications')->where('category', 'notify.inbox.reply_failed')->orderBy('id')->get(['user_id', 'ticket_id'])->all();
}

function isMarked(Ticket $ticket): ?bool
{
    /** @var bool|null $marked */
    $marked = DB::table('ticket_list_items')->where('ticket_id', $ticket->identifier())->value('reply_failed');

    return $marked;
}

it('the author gets ONE bell for a failed reply — a second delivery of the event adds none, a second failure rings again', function (): void {
    [, $conversation, $ticket] = ticketFixture('open');
    $author = User::factory()->create();
    $reply = waitingReply($conversation, $author);

    $eventId = failReply($reply);
    runListProjector($eventId); // C-09

    $bells = failedReplyBells();
    expect($bells)->toHaveCount(1)
        ->and($bells[0]->user_id)->toBe($author->identifier())
        ->and($bells[0]->ticket_id)->toBe($ticket->identifier());

    retryReply($reply);
    failReply($reply);
    expect(failedReplyBells())->toHaveCount(2);
});

it('nobody\'s bell rings for a message no person wrote, for a note, or for an author whose account is off', function (array $attributes, bool $disabled): void {
    [, $conversation] = ticketFixture('open');
    $author = User::factory()->create();
    if ($disabled) {
        $author->forceFill(['disabled_at' => now()])->save();
    }

    failReply(waitingReply($conversation, $author, $attributes));

    expect(failedReplyBells())->toBe([]);
})->with([
    'the AI' => [['author_type' => 'ai', 'author_id' => null], false],
    'the system' => [['author_type' => 'system', 'author_id' => null], false],
    'an internal note' => [['kind' => 'note', 'is_internal' => true], false],
    'a disabled author' => [[], true],
]);

it('no bell when the reply was sent again before the event arrived', function (): void {
    [, $conversation] = ticketFixture('open');
    $reply = waitingReply($conversation, User::factory()->create());
    $machine = app(DeliveryStateMachine::class);
    $machine->transition($reply, DeliveryState::Sending);
    $machine->transition($reply, DeliveryState::FailedFinal, ['reason' => 'network_error'], 'network_error');
    $machine->transition($reply, DeliveryState::Queued, []);

    deliverToInbox('message.failed');

    expect(failedReplyBells())->toBe([]);
});

it('the row is marked, and the mark goes away when the reply is sent again', function (): void {
    [, $conversation, $ticket] = ticketFixture('open');
    $reply = waitingReply($conversation, User::factory()->create());
    failReply($reply);
    expect(isMarked($ticket))->toBeTrue();

    retryReply($reply);
    expect(isMarked($ticket))->toBeFalse();
});

it('a reply WRITTEN AFTER the failure clears the mark; one that was already waiting does not, nor the AI, the system or a note', function (): void {
    [, $conversation, $ticket] = ticketFixture('open');
    $author = User::factory()->create();
    $failed = waitingReply($conversation, $author);
    $alreadyWaiting = waitingReply($conversation, $author); // newer than the failed one, written before it failed
    failReply($failed);

    $machine = app(DeliveryStateMachine::class);
    $machine->transition($alreadyWaiting, DeliveryState::Sending);
    $machine->transition($alreadyWaiting, DeliveryState::Sent);
    deliverToInbox('message.sent');
    expect(isMarked($ticket))->toBeTrue('a reply written before the failure hid it');

    newerReply($conversation, null, ['author_type' => 'ai']);
    newerReply($conversation, null, ['author_type' => 'system']);
    newerReply($conversation, $author, ['kind' => 'note', 'is_internal' => true]);
    expect(isMarked($ticket))->toBeTrue('something that is no staff reply hid the failure');

    newerReply($conversation, User::factory()->create());
    expect(isMarked($ticket))->toBeFalse();
});

it('a failed message of the AI or the system puts no mark on the row', function (string $authorType): void {
    [, $conversation, $ticket] = ticketFixture('open');
    failReply(waitingReply($conversation, null, ['author_type' => $authorType]));

    expect((bool) isMarked($ticket))->toBeFalse();
})->with(['ai', 'system']);

it('an old failure from before this change (no database time on it) is still judged by the time it does carry', function (): void {
    [, $conversation, $ticket] = ticketFixture('open');
    $author = User::factory()->create();
    waitingReply($conversation, $author, ['delivery_state' => 'failed_final', 'delivery_error' => json_encode(['reason' => 'network_error', 'failed_at' => '2099-01-01T00:00:00+00:00'])]);
    newerReply($conversation, $author);
    app(ListProjector::class)->recomputeTicket($ticket->identifier());
    expect(isMarked($ticket))->toBeTrue();

    DB::table('messages')->where('conversation_id', $conversation->identifier())->where('delivery_state', 'failed_final')
        ->update(['delivery_error' => json_encode(['reason' => 'network_error', 'failed_at' => '2020-01-01T00:00:00+00:00'])]);
    app(ListProjector::class)->recomputeTicket($ticket->identifier());
    expect(isMarked($ticket))->toBeFalse();
});

it('SEND AND RESOLVE: the ticket stays resolved, the author gets the bell, and the mark is in the list of RESOLVED tickets', function (): void {
    [$tenant, $conversation, $ticket] = ticketFixture('open');
    activateTenant($tenant);
    $author = inboxScopedActor('All', 'Fixture Resolved Reader');
    $viewId = app(SavedViews::class)->create($author, 'Resolved', ['status' => ['resolved']]);
    $reply = waitingReply($conversation, $author);
    app(TicketTransitionService::class)->transition($ticket, TicketStatus::Resolved, TransitionContext::staff(ticketActor(['tickets.view', 'tickets.status.change', 'tickets.resolve'], 'Fixture Resolver')));
    // The customer opened a new ticket meanwhile: the failure still belongs to the resolved one.
    [$newer] = inboxTicketRow($tenant->identifier(), $conversation->refresh());

    failReply($reply);

    expect($ticket->refresh()->status)->toBe('resolved')
        ->and(array_column(failedReplyBells(), 'ticket_id'))->toBe([$ticket->identifier()])
        ->and((bool) isMarked($newer))->toBeFalse('the new ticket carries the old ticket\'s failure');

    $rows = $this->actingAs($author, 'staff')->getJson('https://localhost/inbox/list?saved='.$viewId)->assertOk()->json('rows');
    expect(array_column($rows, 'reply_failed', 'ticket_id'))->toBe([$ticket->identifier() => true]);

    // The next reply is written in the NEW ticket: the old row must lose its mark too.
    asTenant($tenant, function () use ($conversation, $author, $ticket): void {
        newerReply($conversation, $author);
        expect(isMarked($ticket))->toBeFalse();
    });
});

it('a long reply split in two: when the SECOND part fails, the row is marked', function (): void {
    [, $conversation, $ticket] = ticketFixture('open');
    $author = User::factory()->create();
    $split = fn (int $index): array => ['channel_meta' => json_encode(['split' => ['id' => 'fixture-split', 'index' => $index, 'total' => 2]])];
    $first = waitingReply($conversation, $author, $split(1));
    $second = waitingReply($conversation, $author, $split(2));
    $machine = app(DeliveryStateMachine::class);
    $machine->transition($first, DeliveryState::Sending);
    $machine->transition($first, DeliveryState::Sent);
    deliverToInbox('message.sent');

    failReply($second);

    expect(isMarked($ticket))->toBeTrue()->and(failedReplyBells())->toHaveCount(1);
});

it('the live update of the row carries the mark, so an open list shows it without a reload', function (): void {
    [, $conversation, $ticket] = ticketFixture('open');
    failReply(waitingReply($conversation, User::factory()->create()));
    $row = DB::table('ticket_list_items')->where('ticket_id', $ticket->identifier())->first();

    expect(TicketListItems::patchFor($row)['reply_failed'])->toBeTrue();
});

it('N-01: a failure in one company marks nothing and rings nobody in another', function (): void {
    [$other, , $theirs] = ticketFixture('open');
    app(ListProjector::class)->recomputeTicket($theirs->identifier());
    [, $conversation] = ticketFixture('open');

    failReply(waitingReply($conversation, User::factory()->create()));

    asTenant($other, function () use ($theirs): void {
        expect((bool) isMarked($theirs))->toBeFalse()->and(failedReplyBells())->toBe([]);
    });
});

it('a reply the owner types on the PHONE after the failure clears the mark, on every ticket that carries it', function (): void {
    [$tenant, $conversation, $old] = ticketFixture('open');
    $failed = waitingReply($conversation, User::factory()->create());
    failReply($failed);
    app(TicketTransitionService::class)->transition($old->refresh(), TicketStatus::Resolved, TransitionContext::staff(ticketActor(['tickets.view', 'tickets.status.change', 'tickets.resolve'], 'Fixture Resolver')));
    inboxTicketRow($tenant->identifier(), $conversation->refresh()); // the open ticket is another one now
    expect(isMarked($old))->toBeTrue();

    // Doc 05 FR-11: it comes IN from the channel, written by staff, and has no delivery state.
    $phone = waitingReply($conversation, null, ['direction' => 'in', 'delivery_state' => null]);
    DB::transaction(fn () => app(App\Support\Events\EventPublisher::class)->publish('message.received', [
        'tenant_id' => $tenant->identifier(), 'message_id' => $phone->identifier(), 'conversation_id' => $conversation->identifier(),
        'customer_id' => (string) $conversation->getAttribute('customer_id'), 'kind' => 'text',
    ]));
    deliverToInbox('message.received');

    expect(isMarked($old))->toBeFalse();
});

it('a newer reply that was CANCELED before it left brings the mark back', function (): void {
    [, $conversation, $ticket] = ticketFixture('open');
    $author = User::factory()->create();
    failReply(waitingReply($conversation, $author));
    $newer = newerReply($conversation, $author);
    expect(isMarked($ticket))->toBeFalse();

    app(DeliveryStateMachine::class)->transition($newer, DeliveryState::Canceled, null, 'conversation_blocked');
    deliverToInbox('message.canceled');

    expect(isMarked($ticket))->toBeTrue();
});

it('a ticket that did not exist when the reply was written never gets its failure', function (): void {
    [$tenant, $conversation, $spam] = ticketFixture('open');
    failReply(waitingReply($conversation, User::factory()->create()));
    app(TicketTransitionService::class)->transition($spam->refresh(), TicketStatus::Spam, TransitionContext::staff(ticketActor(['tickets.view', 'tickets.status.change', 'tickets.spam.mark'], 'Fixture Spam Marker'), 'fixture spam'));
    [$newer] = inboxTicketRow($tenant->identifier(), $conversation->refresh());

    app(ListProjector::class)->recomputeTicket($newer->identifier());
    app(ListProjector::class)->recomputeTicket($spam->identifier());

    expect(isMarked($newer))->toBeFalse()->and(isMarked($spam))->toBeTrue();
});

it('an old failure with NO time on it is cleared by any newer reply', function (): void {
    [, $conversation, $ticket] = ticketFixture('open');
    $author = User::factory()->create();
    waitingReply($conversation, $author, ['delivery_state' => 'failed_final', 'delivery_error' => json_encode(['reason' => 'blocked_by_user', 'attempts' => 1])]);
    app(ListProjector::class)->recomputeTicket($ticket->identifier());
    expect(isMarked($ticket))->toBeTrue();

    newerReply($conversation, $author);
    expect(isMarked($ticket))->toBeFalse();
});
