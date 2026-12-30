<?php

declare(strict_types=1);

use App\Domain\Tickets\Assignment\AssignTicket;
use App\Jobs\Inbox\ListProjectorConsumer;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Events\EventPublisher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/*
|--------------------------------------------------------------------------
| Doc 07 FR-26, C-09 — a bell that is carried out late, after something newer
|--------------------------------------------------------------------------
|
| The bell says what is so NOW. An old event that is no longer true rings nobody;
| the list row is read again all the same (it always comes from the rows).
*/

/** @return array{tenantId: string, conversationId: string, ticket: Ticket, admin: User, first: User, second: User} */
function lateBellScene(): array
{
    [$tenant, $conversation, $ticket] = ticketFixture('open');
    $keys = ['tickets.view', 'tickets.assign', 'tickets.assign_self'];

    return [
        'tenantId' => $tenant->identifier(), 'conversationId' => $conversation->identifier(), 'ticket' => $ticket,
        'admin' => ticketActor($keys, 'Fixture Bell Admin'), 'first' => ticketActor($keys, 'Fixture Bell One'), 'second' => ticketActor($keys, 'Fixture Bell Two'),
    ];
}

function lateBellAssign(array $scene, User $to): ListProjectorConsumer
{
    app(AssignTicket::class)->assign(Ticket::query()->findOrFail($scene['ticket']->identifier()), $to, $scene['admin']);

    return new ListProjectorConsumer(relayOutboxRow('ticket.assigned'));
}

/** @return list<string> who was rung, oldest first */
function lateBells(string $category): array
{
    return DB::table('inbox_notifications')->where('category', $category)->orderBy('id')->pluck('user_id')->all();
}

function lateBellSaysOvertaken(ListProjectorConsumer $job, string $event, array $scene): void
{
    Log::shouldHaveReceived('info')->once()->withArgs(fn (string $line, array $context = []): bool => $line === 'outbox.event_overtaken'
        && $context === ['event_id' => $job->eventId, 'event' => $event, 'consumer' => 'ListProjectorConsumer', 'ticket_id' => $scene['ticket']->identifier()]);
}

it('"assigned to you" carried out after somebody else got the ticket rings nobody', function (): void {
    $scene = lateBellScene();
    $old = lateBellAssign($scene, $scene['first']);
    firstTryFails($old);
    secondTryRuns(lateBellAssign($scene, $scene['second']));

    Log::spy();
    secondTryRuns($old);
    expect(lateBells('notify.inbox.assignment'))->toBe([$scene['second']->identifier()], 'the bell gives a person a ticket that somebody else has');
    lateBellSaysOvertaken($old, 'ticket.assigned', $scene);
    expect(DB::table('ticket_list_items')->where('ticket_id', $scene['ticket']->identifier())->value('assignee_id'))->toBe($scene['second']->identifier());
});

it('"assigned to you" that is late but still true rings', function (): void {
    $scene = lateBellScene();
    $only = lateBellAssign($scene, $scene['first']);
    firstTryFails($only);
    secondTryRuns($only);

    expect(lateBells('notify.inbox.assignment'))->toBe([$scene['first']->identifier()]);
});

it('"the reply window closes" carried out late: rings only while the window is still closing', function (string $since): void {
    $scene = lateBellScene();
    lateBellAssign($scene, $scene['first']);
    $window = fn (string $state, int $minutes): string => (string) DB::selectOne(
        'UPDATE conversations SET reply_window_state = ?, reply_window_expires_at = clock_timestamp() + make_interval(mins => ?), open_ticket_id = ? WHERE id = ? RETURNING reply_window_expires_at AS t',
        [$state, $minutes, $scene['ticket']->identifier(), $scene['conversationId']],
    )->t;
    $expires = $window('closing', 90);
    DB::transaction(fn () => app(EventPublisher::class)->publish('telegram.window.closing', [
        'tenant_id' => $scene['tenantId'], 'conversation_id' => $scene['conversationId'], 'expires_at' => $expires,
    ]));
    $closing = new ListProjectorConsumer(relayOutboxRow('telegram.window.closing'));
    firstTryFails($closing);
    if ($since === 'the customer wrote again') {
        $window('open', 1440);
    } elseif ($since === 'the window ended') {
        DB::update('UPDATE conversations SET reply_window_state = \'expired\', reply_window_expires_at = ?::timestamptz - interval \'2 hours\' WHERE id = ?', [$expires, $scene['conversationId']]);
    }

    Log::spy();
    secondTryRuns($closing);
    if ($since !== 'nothing newer') {
        expect(lateBells('notify.inbox.window_closing'))->toBe([], 'the bell warns about a window that is open for a full day, or already closed');
        lateBellSaysOvertaken($closing, 'telegram.window.closing', $scene);
    } else {
        expect(lateBells('notify.inbox.window_closing'))->toBe([$scene['first']->identifier()]);
        Log::shouldNotHaveReceived('info', fn (string $line): bool => $line === 'outbox.event_overtaken');
    }
})->with(['the customer wrote again', 'the window ended', 'nothing newer']);
