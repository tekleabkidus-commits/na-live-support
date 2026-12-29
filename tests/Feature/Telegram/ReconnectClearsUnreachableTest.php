<?php

declare(strict_types=1);

use App\Domain\Conversations\Outbound\LaneWorker;
use App\Domain\Inbox\ReadModels\ViewZsets;
use App\Domain\Sla\Policies\PolicyWriter;
use App\Domain\Telegram\Bots\BotProvisioner;
use App\Domain\Tickets\Reopen\ReopenTicket;
use App\Domain\Tickets\Timers\TicketTimers;
use App\Domain\Tickets\Timers\TicketTimerSweep;
use App\Domain\Tickets\Transitions\TicketStatus;
use App\Domain\Tickets\Transitions\TicketTransitionService;
use App\Domain\Tickets\Transitions\TransitionContext;
use App\Jobs\Conversations\EnqueueOutboundLane;
use App\Jobs\Conversations\NormalizeInbound;
use App\Jobs\Inbox\ListProjectorConsumer;
use App\Jobs\Sla\SlaLifecycleConsumer;
use App\Jobs\Telegram\RouteTelegramUpdate;
use App\Jobs\Telegram\WindowReopenConsumer;
use App\Jobs\Tickets\TicketReopenConsumer;
use App\Models\Conversation;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Models\User;
use App\Providers\TelegramServiceProvider;
use App\Support\Events\ConsumerRegistry;
use App\Support\Events\EventPublisher;
use App\Support\Events\OutboxRelay;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| Doc 05 FR-10 — the "channel unreachable" mark goes away when the channel is back
|--------------------------------------------------------------------------
|
| The support account disconnects and connects again. Telegram gives a NEW
| connection id. The mark was set on every open ticket and nothing removed it,
| so the agent could never answer again.
|
| Nothing is called directly here: Telegram's updates enter by the webhook, the
| admin confirms by the admin door, the agent answers by the composer's door, and
| the real relay builds the consumer jobs. Only api.telegram.org is replaced.
|
| Fixtures are COMMITTED (the relay reads as the platform role), so every test
| cleans up its companies.
*/

const RECONNECT_OWNER = 900000500;
const RECONNECT_CUSTOMER = 900000600;

beforeEach(function (): void {
    $this->reconnectTenants = [];
});

afterEach(function (): void {
    cleanupTenants($this->reconnectTenants);
});

/**
 * A live support account on `conn-old`, a customer who wrote to it, and the open ticket.
 *
 * @return array{tenant: Tenant, bot: string, webhook: string, secret: string, conversation: Conversation, ticket: Ticket, agent: User}
 */
function reconnectScene(string $token = '8144038606:FAKECREDrrrrrrrrrrrrrrrrrrrrrrrrrr'): array
{
    config(['telegram.api_base' => 'http://mock-telegram:8081', 'telegram.webhook_base' => 'https://dev.fixture.example']);
    foreach ([
        App\Domain\Telegram\Api\TelegramBotApi::class,
        App\Domain\Telegram\Api\TelegramApi::class,
        App\Domain\Conversations\Adapters\AdapterRegistry::class,
    ] as $singleton) {
        app()->forgetInstance($singleton);
    }
    (new TelegramServiceProvider(app()))->boot(); // production's own wiring, over the mock origin
    Http::delete('http://mock-telegram:8081/_recorded');
    Queue::fake()->except([RouteTelegramUpdate::class, NormalizeInbound::class, EnqueueOutboundLane::class]);

    commitFixtures();
    $tenant = activateTenant(createTenant());
    test()->reconnectTenants = [...test()->reconnectTenants, $tenant->identifier()];
    bindTenant($tenant);
    app(PolicyWriter::class)->create([
        'name' => 'Fixture reconnect', 'match_conditions' => [], 'clock_mode' => 'calendar',
        'targets' => ['normal' => ['first_response_s' => 600, 'next_response_s' => 900, 'resolution_s' => 86400]],
    ], (string) Str::uuid7());
    $registered = app(BotProvisioner::class)->register($token, 'business');
    $agent = grantPermissions(inboxScopedActor('All', 'Reconnect'), ['tickets.view', 'conversations.view', 'views.manage', 'tickets.reply', 'tickets.status.change', 'tickets.reopen', 'telegram.connections.manage'], 'Reconnect Role');

    $scene = [
        'tenant' => $tenant, 'bot' => $registered['bot']->id, 'agent' => $agent,
        'webhook' => '/api/webhooks/telegram/'.Str::afterLast($registered['webhook_url'], '/'),
        'secret' => collect(Http::get('http://mock-telegram:8081/_recorded')->json('calls'))->where('method', 'setWebhook')->last()['params']['secret_token'],
    ];
    accountUpdate($scene, 'conn-old');
    adminConfirms($scene, 'conn-old');
    chatMessage($scene, 'conn-old', 81001);
    $scene['conversation'] = asTenant($tenant, fn (): Conversation => Conversation::query()->sole());
    $scene['ticket'] = reconnectTicket($scene);
    followEvents($scene);

    expect(ticketMark($scene))->toBe(['ticket' => false, 'list' => false, 'rescue' => false, 'sla_paused' => false], 'fixture failed: a healthy ticket');

    return $scene;
}

function reconnectTicket(array $scene, array $attributes = []): Ticket
{
    return asTenant($scene['tenant'], function () use ($scene, $attributes): Ticket {
        if ($attributes['linked_work'] ?? false) { // it does not take the conversation's one open slot
            $id = (string) Str::uuid7();
            DB::table('tickets')->insert([...[
                'id' => $id, 'tenant_id' => $scene['tenant']->identifier(), 'conversation_id' => $scene['conversation']->identifier(),
                'customer_id' => $scene['conversation']->customer_id, 'number' => random_int(1, 2_000_000_000),
                'status' => 'open', 'priority' => 'normal', 'source' => 'agent',
            ], ...$attributes]);
            $ticket = Ticket::query()->findOrFail($id);
        } else {
            [$ticket] = inboxTicketRow($scene['tenant']->identifier(), $scene['conversation'], 'open', $attributes);
        }
        publishTicketCreated($scene['tenant'], $ticket);

        return $ticket;
    });
}

function telegramPost(array $scene, array $update): void
{
    test()->postJson($scene['webhook'], $update, ['X-Telegram-Bot-Api-Secret-Token' => $scene['secret']])->assertStatus(202);
}

/** Telegram's own report about the support account: connected, read-only, or disconnected. */
function accountUpdate(array $scene, string $connection, bool $enabled = true, bool $canReply = true): void
{
    telegramPost($scene, ['update_id' => random_int(1, 899_999_999), 'business_connection' => [
        'id' => $connection, 'user' => ['id' => RECONNECT_OWNER, 'is_bot' => false, 'first_name' => 'Fixture Account'],
        'user_chat_id' => RECONNECT_OWNER, 'date' => 1754700000, 'is_enabled' => $enabled, 'can_reply' => $canReply,
        'rights' => ['can_reply' => $canReply],
    ]]);
}

/** @return array<string, mixed> */
function chatUpdate(string $connection, int $messageId, int $from = RECONNECT_CUSTOMER): array
{
    return ['update_id' => 970000000 + $messageId, 'business_message' => [
        'message_id' => $messageId, 'date' => 1754700000, 'text' => '[FIXTURE] message '.$messageId,
        'business_connection_id' => $connection,
        'from' => ['id' => $from, 'is_bot' => false, 'first_name' => 'Fixture'],
        'chat' => ['id' => RECONNECT_CUSTOMER, 'type' => 'private', 'first_name' => 'Fixture'],
    ]];
}

function chatMessage(array $scene, string $connection, int $messageId, int $from = RECONNECT_CUSTOMER): void
{
    telegramPost($scene, chatUpdate($connection, $messageId, $from));
}

function adminConfirms(array $scene, string $connection): void
{
    test()->actingAs($scene['agent'], 'staff')
        ->postJson("https://localhost/api/staff/admin/telegram/connections/{$connection}/confirm")->assertOk();
}

/**
 * The relay, then the workers, until nothing new is published.
 *
 * @return list<ListProjectorConsumer|SlaLifecycleConsumer|WindowReopenConsumer|TicketReopenConsumer>
 */
function followEvents(array $scene): array
{
    $consumers = [TicketReopenConsumer::class, SlaLifecycleConsumer::class, WindowReopenConsumer::class, ListProjectorConsumer::class];
    $ran = [];
    do {
        $before = array_map(static fn (string $class): int => Queue::pushed($class)->count(), $consumers);
        $relayed = asPlatformWorker(static fn (): int => app(OutboxRelay::class)->relayBatch());
        foreach ($consumers as $i => $class) {
            foreach (Queue::pushed($class)->slice($before[$i]) as $job) {
                if ($job->tenantId === $scene['tenant']->identifier()) {
                    runJobAgain($scene, $job);
                    $ran[] = $job;
                }
            }
        }
    } while ($relayed > 0);

    return $ran;
}

function runJobAgain(array $scene, object $job): void
{
    asTenant($scene['tenant'], static fn (): mixed => app()->call([$job, 'handle']));
}

/** What the four places say about one ticket. */
function ticketMark(array $scene, ?Ticket $ticket = null): array
{
    $id = ($ticket ?? $scene['ticket'])->identifier();

    return asTenant($scene['tenant'], static fn (): array => [
        'ticket' => DB::table('tickets')->where('id', $id)->value('channel_unreachable'),
        'list' => DB::table('ticket_list_items')->where('ticket_id', $id)->value('channel_unreachable'),
        'rescue' => in_array($id, app(ViewZsets::class)->allIds('rescue'), true),
        'sla_paused' => slaPaused($id),
    ]);
}

/** Every running clock of the ticket says the same: paused with no timer, or running with one. */
function slaPaused(string $ticketId): bool|string
{
    $clocks = DB::table('sla_instance_stages as s')->join('sla_instances as i', 'i.id', '=', 's.instance_id')
        ->where('i.ticket_id', $ticketId)->whereNull('s.cleared_at')
        ->selectRaw('s.id, s.stage, s.target_at, s.pauses @> \'[{"reason":"channel_unreachable","until":null}]\'::jsonb as paused')->get()
        ->map(static fn (object $s): string => $s->stage.($s->paused ? ' paused' : ' running')
            .(is_numeric(Redis::connection('durable')->command('zscore', ['sla_timers', $s->id])) && $s->target_at !== null ? ' +timer' : ' no-timer'));

    return match (true) {
        $clocks->isNotEmpty() && $clocks->every(static fn (string $c): bool => str_ends_with($c, ' paused no-timer')) => true,
        $clocks->isNotEmpty() && $clocks->every(static fn (string $c): bool => str_ends_with($c, ' running +timer')) => false,
        default => 'MIXED: '.$clocks->implode(', '),
    };
}

const MARKED = ['ticket' => true, 'list' => true, 'rescue' => true, 'sla_paused' => true];
const NOT_MARKED = ['ticket' => false, 'list' => false, 'rescue' => false, 'sla_paused' => false];

/** The account disconnects; every place shows the mark. */
function accountDisconnects(array $scene, string $connection = 'conn-old'): void
{
    accountUpdate($scene, $connection, enabled: false);
    followEvents($scene);
    expect(ticketMark($scene)['ticket'])->toBeTrue('fixture failed: the disconnect did not mark the ticket');
}

function ticketStatus(array $scene): string
{
    return asTenant($scene['tenant'], static fn (): string => (string) DB::table('tickets')->where('id', $scene['ticket']->identifier())->value('status'));
}

function staffResolves(array $scene): void
{
    asTenant($scene['tenant'], fn () => app(TicketTransitionService::class)->transition(
        Ticket::query()->findOrFail($scene['ticket']->identifier()), TicketStatus::Resolved, TransitionContext::staff($scene['agent'])));
    followEvents($scene);
}

function threadOf(array $scene): array
{
    return test()->actingAs($scene['agent'], 'staff')
        ->getJson('https://localhost/inbox/thread/'.$scene['conversation']->identifier())->assertOk()->json();
}

it('the reported bug: disconnect, reconnect under a NEW id, admin confirms, customer writes — the agent can send again', function (): void {
    $scene = reconnectScene();
    $statusEvents = fn (): int => asTenant($scene['tenant'], static fn (): int => DB::table('outbox')->whereIn('name', ['ticket.status_changed', 'ticket.reopened'])->count());
    $before = $statusEvents();
    $blocked = ['ticket' => true, 'list' => true, 'rescue' => true]; // the SLA pause has its own test below

    accountDisconnects($scene);
    expect(ticketMark($scene))->toMatchArray($blocked)
        ->and(threadOf($scene)['tickets'][0]['channel_unreachable'])->toBeTrue();

    accountUpdate($scene, 'conn-new');
    adminConfirms($scene, 'conn-new');
    followEvents($scene);
    expect(ticketMark($scene))->toMatchArray($blocked, 'the customer has not written on the new line: a reply would still leave on the dead one');

    chatMessage($scene, 'conn-new', 81002);
    followEvents($scene);
    expect(ticketMark($scene))->toBe(NOT_MARKED)
        ->and(ticketStatus($scene))->toBe('open')
        ->and($statusEvents())->toBe($before, 'Doc 06 EC-10: the mark changes no status');

    $thread = threadOf($scene);
    expect($thread['tickets'][0]['channel_unreachable'])->toBeFalse('the composer stays locked')
        ->and($thread['conversation']['connection_state'])->toBe('active');

    $reply = test()->actingAs($scene['agent'], 'staff')
        ->postJson('https://localhost/inbox/thread/'.$scene['conversation']->identifier().'/reply', ['body' => 'We are back.'])
        ->assertStatus(201)->json('message_id');
    asTenant($scene['tenant'], static fn (): int => app(LaneWorker::class)->processOnce(CarbonImmutable::now('UTC')));
    expect(asTenant($scene['tenant'], static fn (): mixed => DB::table('messages')->where('id', $reply)->value('delivery_state')))->toBe('sent');
    $sent = collect(Http::get('http://mock-telegram:8081/_recorded')->json('calls'))->where('method', 'sendMessage')->last();
    expect($sent['params']['business_connection_id'])->toBe('conn-new')->and($sent['params']['text'])->toBe('We are back.');
});

it('the live tickets of today: the conversation ALREADY has the new id and the ticket is still marked — the next customer message removes it', function (): void {
    $scene = reconnectScene();
    accountDisconnects($scene);
    accountUpdate($scene, 'conn-new');
    adminConfirms($scene, 'conn-new');
    asTenant($scene['tenant'], fn () => DB::table('conversations')->where('id', $scene['conversation']->identifier())->update(['business_connection_id' => 'conn-new']));

    chatMessage($scene, 'conn-new', 81002);
    followEvents($scene);

    expect(ticketMark($scene))->toBe(NOT_MARKED);
});

it('the admin confirms the same connection again: the marks of THAT connection go, another account\'s stay', function (): void {
    $scene = reconnectScene();
    accountDisconnects($scene);
    $other = asTenant($scene['tenant'], function () use ($scene): Ticket {
        $conversation = anotherConversation($scene['tenant']->identifier());
        DB::table('conversations')->where('id', $conversation->identifier())->update(['channel' => 'telegram', 'channel_ref_id' => $scene['bot'], 'business_connection_id' => 'conn-other']);

        return inboxTicketRow($scene['tenant']->identifier(), $conversation, 'open', ['channel_unreachable' => true])[0];
    });

    accountUpdate($scene, 'conn-old');
    followEvents($scene);
    expect(ticketMark($scene))->toBe(MARKED, 'SEC-04: nobody has confirmed the account yet');

    adminConfirms($scene, 'conn-old');
    followEvents($scene);
    expect(ticketMark($scene))->toBe(NOT_MARKED)
        ->and(ticketMark($scene, $other)['ticket'])->toBeTrue()
        ->and(ticketStatus($scene))->toBe('open');
});

it('a paused connection removes nothing; when it becomes active the marks go', function (): void {
    $scene = reconnectScene();
    accountDisconnects($scene);

    accountUpdate($scene, 'conn-old', canReply: false);
    followEvents($scene);
    expect(ticketMark($scene))->toBe(MARKED);

    accountUpdate($scene, 'conn-old');
    followEvents($scene);
    expect(ticketMark($scene))->toBe(NOT_MARKED);
});

it('a message on a pending, paused or revoked connection never removes the mark — not even when the state changed after the message was let in', function (string $state): void {
    $scene = reconnectScene();
    accountDisconnects($scene);
    accountUpdate($scene, 'conn-new');
    asTenant($scene['tenant'], fn () => DB::table('telegram_business_connections')->where('connection_id', 'conn-new')->update(['state' => $state]));

    chatMessage($scene, 'conn-new', 81002); // the router holds it
    asTenant($scene['tenant'], fn () => NormalizeInbound::dispatch('telegram', $scene['bot'], ['bot' => $scene['bot'], 'update' => chatUpdate('conn-new', 81003), 'owner_phone' => false]));
    followEvents($scene);

    expect(asTenant($scene['tenant'], fn (): bool => DB::table('messages')->where('external_message_id', '81003')->exists()))->toBeTrue('fixture failed: the late message was not stored')
        ->and(ticketMark($scene))->toBe(MARKED);
})->with(['pending', 'paused', 'revoked']);

it('a message typed on the owner\'s phone does not remove the mark; the customer\'s own message does', function (): void {
    $scene = reconnectScene();
    accountDisconnects($scene);
    accountUpdate($scene, 'conn-new');
    adminConfirms($scene, 'conn-new');

    chatMessage($scene, 'conn-new', 81002, from: RECONNECT_OWNER);
    followEvents($scene);
    expect(asTenant($scene['tenant'], fn (): mixed => DB::table('messages')->where('external_message_id', '81002')->value('author_type')))->toBe('agent')
        ->and(ticketMark($scene))->toMatchArray(['ticket' => true, 'list' => true, 'rescue' => true]);

    chatMessage($scene, 'conn-new', 81003);
    followEvents($scene);
    expect(ticketMark($scene))->toBe(NOT_MARKED);
});

it('C-09: every event delivered twice changes nothing more, and an old one cannot undo a newer disconnect', function (): void {
    $scene = reconnectScene();
    accountUpdate($scene, 'conn-old', enabled: false);
    accountUpdate($scene, 'conn-old', enabled: false);
    $revoked = followEvents($scene);
    accountUpdate($scene, 'conn-new');
    adminConfirms($scene, 'conn-new');
    adminConfirms($scene, 'conn-new');
    chatMessage($scene, 'conn-new', 81002);
    chatMessage($scene, 'conn-new', 81002);
    $back = followEvents($scene);
    $pauses = fn (): array => asTenant($scene['tenant'], static fn (): array => DB::table('sla_instance_stages')->orderBy('id')->pluck('pauses')->all());
    $recorded = $pauses();

    foreach ([...$revoked, ...$back] as $job) {
        runJobAgain($scene, $job);
    }
    expect(ticketMark($scene))->toBe(NOT_MARKED)->and($pauses())->toBe($recorded);

    accountDisconnects($scene, 'conn-new');
    chatMessage($scene, 'conn-new', 81002);
    foreach ($back as $job) {
        runJobAgain($scene, $job);
    }
    expect(ticketMark($scene))->toBe(MARKED, 'an old event removed the mark of a newer disconnect');
});

it('N-01: two companies whose connections carry the SAME id — neither a message nor a confirm touches the other company\'s ticket', function (): void {
    $theirs = reconnectScene();
    accountDisconnects($theirs);
    $ours = reconnectScene('8144038607:FAKECREDssssssssssssssssssssssssss');
    accountDisconnects($ours);

    accountUpdate($ours, 'conn-old');
    adminConfirms($ours, 'conn-old');
    followEvents($ours);
    expect(ticketMark($ours))->toBe(NOT_MARKED)
        ->and(ticketMark($theirs))->toBe(MARKED, 'our confirm removed their mark');

    // Now a message. THEIR conn-new is active, OURS is not confirmed: only our own state may count.
    accountDisconnects($ours);
    accountUpdate($theirs, 'conn-new');
    adminConfirms($theirs, 'conn-new');
    asTenant($theirs['tenant'], fn () => DB::table('conversations')->where('id', $theirs['conversation']->identifier())->update(['business_connection_id' => 'conn-new']));
    accountUpdate($ours, 'conn-new');
    asTenant($ours['tenant'], fn () => NormalizeInbound::dispatch('telegram', $ours['bot'], ['bot' => $ours['bot'], 'update' => chatUpdate('conn-new', 81003), 'owner_phone' => false]));
    followEvents($ours);
    expect(ticketMark($ours))->toBe(MARKED, 'another company\'s active connection removed our mark');

    adminConfirms($ours, 'conn-new');
    asTenant($ours['tenant'], fn () => DB::table('tickets')->update(['channel_unreachable' => true])); // so it is the message that removes it
    chatMessage($ours, 'conn-new', 81004);
    followEvents($ours);
    expect(ticketMark($ours))->toBe(NOT_MARKED)
        ->and(ticketMark($theirs)['ticket'])->toBeTrue('our message removed their mark');
});

it('every ticket of the conversation follows, not only the open one: a linked-work ticket too', function (): void {
    $scene = reconnectScene();
    $linked = reconnectTicket($scene, ['linked_work' => true]);
    followEvents($scene);
    accountDisconnects($scene);
    expect(ticketMark($scene, $linked))->toBe(MARKED);
    accountUpdate($scene, 'conn-new');
    adminConfirms($scene, 'conn-new');
    followEvents($scene); // long before the customer writes: the connection event cannot help the rows

    chatMessage($scene, 'conn-new', 81002);
    followEvents($scene);

    expect(ticketMark($scene))->toBe(NOT_MARKED)
        ->and(ticketMark($scene, $linked))->toBe(NOT_MARKED);
});

it('a ticket resolved while the line was down is not locked when the customer\'s message reopens it', function (): void {
    $scene = reconnectScene();
    accountDisconnects($scene);
    staffResolves($scene);
    accountUpdate($scene, 'conn-new');
    adminConfirms($scene, 'conn-new');

    chatMessage($scene, 'conn-new', 81002);
    followEvents($scene);

    expect(ticketStatus($scene))->toBe('open')
        ->and(ticketMark($scene))->toBe(NOT_MARKED);
});

it('Doc 12 FR-08: the SLA pause follows the mark — it starts at the disconnect, a confirm alone does not end it, the customer\'s message does', function (): void {
    $scene = reconnectScene();
    $pauses = fn (): array => asTenant($scene['tenant'], static fn (): array => array_values(array_unique(DB::table('sla_instance_stages')
        ->whereNull('cleared_at')->where('stage', 'first_response')->pluck('pauses')->all())));

    accountDisconnects($scene);
    expect(ticketMark($scene)['sla_paused'])->toBeTrue('the agent is told "SLA paused" (Doc 06 BR-07) and the clock runs on');
    $from = json_decode($pauses()[0], true)[0]['from'];

    accountUpdate($scene, 'conn-new');
    adminConfirms($scene, 'conn-new');
    followEvents($scene);
    expect(ticketMark($scene)['sla_paused'])->toBeTrue();

    chatMessage($scene, 'conn-new', 81002);
    followEvents($scene);
    $received = asTenant($scene['tenant'], static fn (): mixed => DB::table('outbox')->where('name', 'message.received')->orderByDesc('event_id')->value('occurred_at'));
    expect(ticketMark($scene)['sla_paused'])->toBeFalse()
        ->and(json_decode($pauses()[0], true))->toBe([['from' => $from, 'until' => $received, 'reason' => 'channel_unreachable']]);
});

it('the SLA stays paused while the reply window is closed, although the account is back — and runs again when the customer writes', function (): void {
    $scene = reconnectScene();
    asTenant($scene['tenant'], fn () => DB::transaction(function () use ($scene): void {
        DB::table('conversations')->where('id', $scene['conversation']->identifier())->update(['reply_window_state' => 'expired']);
        app(EventPublisher::class)->publish('telegram.window.expired', [
            'tenant_id' => $scene['tenant']->identifier(), 'conversation_id' => $scene['conversation']->identifier(), 'expires_at' => null,
        ]);
    }));
    $expired = followEvents($scene);
    expect(ticketMark($scene))->toBe([...NOT_MARKED, 'sla_paused' => true], 'fixture failed: the expired window did not pause');
    accountDisconnects($scene);

    accountUpdate($scene, 'conn-old');
    adminConfirms($scene, 'conn-old');
    followEvents($scene);
    expect(ticketMark($scene))->toBe([...NOT_MARKED, 'sla_paused' => true], 'nobody can answer an expired window (Doc 05 FR-22)');

    chatMessage($scene, 'conn-old', 81002);
    followEvents($scene);
    expect(ticketMark($scene))->toBe(NOT_MARKED);

    foreach ($expired as $job) {
        runJobAgain($scene, $job);
    }
    expect(ticketMark($scene))->toBe(NOT_MARKED, 'C-09: the old "expired" event, delivered again, stopped the clock');
});

it('a clock that starts while the ticket is marked is paused too: staff reopen it while the line is still down', function (): void {
    $scene = reconnectScene();
    accountDisconnects($scene);
    staffResolves($scene);
    asTenant($scene['tenant'], fn () => app(ReopenTicket::class)->reopenByStaff(Ticket::query()->findOrFail($scene['ticket']->identifier()), $scene['agent'], '[FIXTURE] not solved'));
    // And a ticket that got the mark before its own first event was handled.
    $late = reconnectTicket($scene, ['linked_work' => true, 'channel_unreachable' => true]);
    followEvents($scene);
    expect(ticketStatus($scene))->toBe('open')
        ->and(ticketMark($scene))->toBe(MARKED)
        ->and(ticketMark($scene, $late))->toBe(MARKED);
});

it('the list row is read after the SLA consumer wrote the new due time', function (string $event): void {
    $order = array_flip(ConsumerRegistry::consumersFor($event));
    expect($order[SlaLifecycleConsumer::class])->toBeLessThan($order[ListProjectorConsumer::class]);
})->with(['telegram.connection.revoked', 'telegram.connection.active']);

it('the SLA return survives a failure in the middle: the retry arms the timer again', function (): void {
    $scene = reconnectScene();
    accountDisconnects($scene);
    accountUpdate($scene, 'conn-old');
    adminConfirms($scene, 'conn-old');
    asPlatformWorker(static fn (): int => app(OutboxRelay::class)->relayBatch());
    $job = Queue::pushed(SlaLifecycleConsumer::class)->last();

    $port = config('database.redis.durable.port');
    $broken = static function (mixed $port): void {
        config(['database.redis.durable.port' => $port]);
        app()->forgetInstance('redis');
        Redis::clearResolvedInstance('redis');
    };
    $broken(1);
    try {
        expect(fn () => runJobAgain($scene, $job))->toThrow(RedisException::class);
    } finally {
        $broken($port);
    }

    runJobAgain($scene, $job);
    expect(ticketMark($scene)['sla_paused'])->toBeFalse();
});

it('C-09: a message from BEFORE the disconnect, handled late, does not end the pause: the time without a line is not lost', function (): void {
    $scene = reconnectScene();
    chatMessage($scene, 'conn-old', 81002);
    $old = followEvents($scene);
    DB::select('SELECT pg_sleep(1.1)'); // occurred_at is kept to the whole second
    accountDisconnects($scene);
    accountUpdate($scene, 'conn-old');
    adminConfirms($scene, 'conn-old'); // the mark is gone, its event is not handled yet

    foreach ($old as $job) {
        runJobAgain($scene, $job);
    }
    expect(ticketMark($scene)['sla_paused'])->toBeTrue();
    followEvents($scene);
    expect(ticketMark($scene))->toBe(NOT_MARKED);
});

it('Doc 06 FR-07: a resolved ticket whose auto-close was held by the mark is closed after the line is back', function (): void {
    $scene = reconnectScene();
    accountDisconnects($scene);
    staffResolves($scene);
    asTenant($scene['tenant'], function () use ($scene): void {
        DB::table('tickets')->where('id', $scene['ticket']->identifier())->update(['auto_close_at' => DB::raw("clock_timestamp() - interval '1 minute'")]);
        app(TicketTimers::class)->add(app(TicketTimers::class)->member($scene['ticket']), 1);
    });
    $sweep = fn () => asPlatformWorker(static fn (): array => app(TicketTimerSweep::class)->sweep());
    $sweep();
    $sweep();
    expect(ticketStatus($scene))->toBe('resolved', 'BR-07: never closed while the mark is on');

    accountUpdate($scene, 'conn-old');
    adminConfirms($scene, 'conn-old');
    $sweep();
    expect(ticketStatus($scene))->toBe('closed');
});

it('Doc 04 FR-11: a blocked customer\'s message is only stored — the mark stays until a message that counts', function (): void {
    $scene = reconnectScene();
    accountDisconnects($scene);
    accountUpdate($scene, 'conn-new');
    adminConfirms($scene, 'conn-new');
    $state = fn (string $state) => asTenant($scene['tenant'], fn () => DB::table('conversations')->where('id', $scene['conversation']->identifier())->update(['state' => $state]));

    $state('blocked');
    chatMessage($scene, 'conn-new', 81002);
    followEvents($scene);
    expect(ticketMark($scene))->toBe(MARKED);

    $state('active');
    chatMessage($scene, 'conn-new', 81003);
    followEvents($scene);
    expect(ticketMark($scene))->toBe(NOT_MARKED);
});

it('a disconnect that is being saved at this moment is waited for: the message cannot remove its mark', function (): void {
    $scene = reconnectScene();
    accountDisconnects($scene);
    accountUpdate($scene, 'conn-new');
    adminConfirms($scene, 'conn-new');

    $other = DB::connection('pgsql_platform');
    $other->beginTransaction();
    try {
        $other->table('telegram_business_connections')->where('tenant_id', $scene['tenant']->identifier())->where('connection_id', 'conn-new')->update(['state' => 'revoked']);
        DB::statement("SET lock_timeout = '300ms'");
        expect(fn () => asTenant($scene['tenant'], fn () => NormalizeInbound::dispatchSync('telegram', $scene['bot'], ['bot' => $scene['bot'], 'update' => chatUpdate('conn-new', 81002), 'owner_phone' => false])))
            ->toThrow(QueryException::class, 'lock timeout');
    } finally {
        $other->rollBack();
        DB::statement('RESET lock_timeout');
    }
    expect(ticketMark($scene)['ticket'])->toBeTrue();
});
