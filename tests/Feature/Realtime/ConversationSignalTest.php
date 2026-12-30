<?php

declare(strict_types=1);

use App\Domain\Conversations\Notes\NotesWriter;
use App\Domain\Conversations\Realtime\RealtimePusher;
use App\Domain\Webchat\WebchatAdapter;
use App\Events\Conversations\RealtimePush;
use App\Jobs\Inbox\ConversationSignalConsumer;
use App\Support\Events\ConsumerRegistry;
use App\Support\Events\EventCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| Doc 04 FR-25 / Doc 07 FR-04 / N-04 — the signal for the open conversation: ids only
|--------------------------------------------------------------------------
*/

const CONVERSATION_SIGNALS = [
    'message.queued', 'message.sent', 'message.delivered', 'message.failed', 'message.canceled', 'message.edited',
    'message.deleted', 'note.added', 'media.stored', 'media.infected', 'ticket.created', 'ticket.status_changed',
    'ticket.assigned', 'ticket.transferred', 'conversation.lane_skipped',
];

function signalFor(string $event, array $payload): void
{
    (new ConversationSignalConsumer(inboxSeedEvent($event, $payload)))->handle(app(RealtimePusher::class));
}

it('subscribes to exactly the events that change an open conversation, on the broadcasts family', function (): void {
    $mapped = array_keys(array_filter(ConsumerRegistry::map(), fn (array $c): bool => in_array(ConversationSignalConsumer::class, $c, true)));

    expect($mapped)->toEqualCanonicalizing(CONVERSATION_SIGNALS)
        ->and((new ConversationSignalConsumer('x'))->queue)->toBe('broadcasts');
});

it('carries ids only, whatever the event carries', function (string $event): void {
    [$tenant, $conversation, $ticket] = ticketFixture('open');
    Event::fake([RealtimePush::class]);
    $payload = array_fill_keys(EventCatalog::definition($event)['payload'], 'SECRET TEXT');
    $ids = ['conversation_id' => $conversation->identifier()];
    if (array_key_exists('message_id', $payload)) {
        $ids['message_id'] = (string) Str::uuid7();
    }
    if (array_key_exists('ticket_id', $payload)) {
        $ids['ticket_id'] = $ticket->identifier();
    }

    signalFor($event, ['tenant_id' => $tenant->identifier(), 'body' => 'SECRET TEXT', 'customer_name' => 'SECRET TEXT'] + $ids + $payload);

    Event::assertDispatchedTimes(RealtimePush::class, 1);
    Event::assertDispatched(RealtimePush::class, fn (RealtimePush $p): bool => $p->eventName === $event
        && $p->channelName === sprintf('tenant.%s.conversation.%s', $tenant->identifier(), $conversation->identifier())
        && $p->payload === ['v' => 1] + $ids);
})->with(CONVERSATION_SIGNALS);

it('N-04: a note on a WEBSITE conversation reaches the staff channel only — no text, no name, no visitor channel', function (): void {
    [$tenant, $conversation] = ticketFixture('open');
    $visitorId = 'v_'.Str::random(12);
    DB::table('conversations')->where('id', $conversation->identifier())->update(['channel' => WebchatAdapter::CHANNEL, 'external_chat_id' => $visitorId]);
    $author = ticketActor(['tickets.note', 'tickets.view'], 'Fixture Note Role');
    Event::fake([RealtimePush::class]);

    app(NotesWriter::class)->addNote($conversation->fresh(), $author, 'SECRET NOTE TEXT');
    $row = DB::table('outbox')->where('name', 'note.added')->sole();
    signalFor('note.added', json_decode((string) $row->payload, true));

    // EVERY consumer of note events, not only this one, stays away from the visitor.
    foreach (['note.added', 'note.mentioned'] as $event) {
        foreach (ConsumerRegistry::consumersFor($event) as $class) {
            expect(str_starts_with($class, 'App\\Jobs\\Webchat\\'))->toBeFalse("{$class} would carry a note towards a visitor");
        }
    }
    $pushes = Event::dispatched(RealtimePush::class)->map(fn (array $args): RealtimePush => $args[0]);
    expect($pushes)->toHaveCount(1);
    $push = $pushes->first();
    expect((string) $push->broadcastOn())->toBe("presence-tenant.{$tenant->identifier()}.conversation.{$conversation->identifier()}")
        ->and(array_keys($push->payload))->toBe(['v', 'conversation_id', 'message_id'])
        ->and(json_encode($push->payload))->not->toContain('SECRET')
        ->and(json_encode($push->payload))->not->toContain($visitorId);
});

it('N-04: a website visitor cannot listen to the staff conversation channel, not even through their own door', function (): void {
    config(['broadcasting.default' => 'reverb']);
    [$tenant, , $key] = widgetFixture();
    $issued = widgetSession($key)->assertCreated();
    require base_path('routes/channels.php');
    $visitorId = (string) $issued->json('visitor_id');
    $ask = function (string $channel) use ($key, $issued) {
        app('auth')->forgetGuards();

        return test()->withHeaders(['Origin' => WIDGET_ORIGIN, 'Authorization' => 'Bearer '.$key, 'X-Visitor-Token' => $issued->json('token')])
            ->withUnencryptedCookie('nlw_visitor', visitorCookieFrom($issued))->withCredentials()
            ->postJson('https://localhost/api/widget/v1/broadcasting/auth', ['channel_name' => $channel, 'socket_id' => '1.1']);
    };

    // Positive control: this visitor IS admitted to their own thread.
    $ask("private-tenant.{$tenant->identifier()}.visitor.{$visitorId}.thread")->assertOk();
    $conversationId = (string) Str::uuid7();
    $ask("presence-tenant.{$tenant->identifier()}.conversation.{$conversationId}")->assertForbidden();
    $ask("private-tenant.{$tenant->identifier()}.conversation.{$conversationId}")->assertForbidden();
});
