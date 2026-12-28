<?php

declare(strict_types=1);

use App\Domain\Conversations\Outbound\ComposeOutbound;
use App\Domain\Conversations\Outbound\LaneWorker;
use App\Domain\Inbox\ReadModels\ListProjector;
use App\Domain\Sla\Policies\PolicyWriter;
use App\Domain\Telegram\Bots\BotProvisioner;
use App\Jobs\Conversations\EnqueueOutboundLane;
use App\Jobs\Conversations\NormalizeInbound;
use App\Jobs\Sla\SlaLifecycleConsumer;
use App\Jobs\Telegram\RouteTelegramUpdate;
use App\Models\Conversation;
use App\Models\Tenant;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Events\EventPublisher;
use App\Support\Events\OutboxRelay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| Doc 12 FR-09 — the reply clocks stop when an agent answers, END TO END
|--------------------------------------------------------------------------
|
| "first_response clears on Doc 06 FR-24's first_response_at; next_response
| re-arms on each customer message while open-family, clears on staff public
| reply."
|
| The consumer once looked for the author `staff`, which messages.author_type
| cannot hold, so no agent's reply ever stopped a clock. The other suites call
| StageLifecycle::onStaffReply() themselves and stayed green. Nothing here does:
| the reply enters by the composer's own door, the lane sends it, the relay
| carries the real `message.sent` and builds the job, and the job is run.
| A message the account owner types on the PHONE is a staff reply as well (owner ruling
| 2026-12-28). It arrives as `message.received`, so it enters by the Telegram webhook.
|
| Fixtures are COMMITTED (the relay reads as the platform role, and each step
| needs its own database time), so every test cleans up its tenant.
*/

/**
 * An open ticket whose two reply clocks run: the ticket was created, then the customer wrote.
 *
 * @return array{tenant: Tenant, conversation: Conversation, ticket: Ticket, agent: User}
 */
function replyClockScene(): array
{
    Queue::fake()->except([EnqueueOutboundLane::class]);
    [$tenant, $conversation, $ticket] = ticketFixture('open');
    activateTenant($tenant);
    registerFakeChannel();
    replyClockPolicy();
    $agent = grantPermissions(inboxScopedActor('All', 'Reply Clock'), ['tickets.view', 'conversations.view', 'tickets.reply', 'tickets.note', 'tickets.status.change'], 'Reply Clock Role');
    publishTicketCreated($tenant, $ticket);
    app(ListProjector::class)->recomputeTicket($ticket->identifier()); // the composer finds the ticket by its inbox row
    commitFixtures();

    $scene = ['tenant' => $tenant, 'conversation' => $conversation, 'ticket' => $ticket, 'agent' => $agent];
    customerWrites($scene);
    runSlaJobs($scene);
    expect(liveClocks($scene))->toBe(['first_response', 'next_response', 'resolution'], 'fixture failed: the clocks are not running');

    return $scene;
}

function replyClockPolicy(): void
{
    app(PolicyWriter::class)->create([
        'name' => 'Fixture reply clocks', 'match_conditions' => [], 'clock_mode' => 'calendar',
        'targets' => ['normal' => ['first_response_s' => 600, 'next_response_s' => 900, 'resolution_s' => 86400]],
    ], (string) Str::uuid7());
}

function customerWrites(array $scene): void
{
    asTenant($scene['tenant'], function () use ($scene): void {
        $tenantId = $scene['tenant']->identifier();
        $conversationId = $scene['conversation']->identifier();
        DB::transaction(fn (): string => app(EventPublisher::class)->publish('message.received', [
            'tenant_id' => $tenantId,
            'message_id' => reopenCustomerMessage($tenantId, $conversationId),
            'conversation_id' => $conversationId,
            'customer_id' => $scene['conversation']->customer_id,
            'kind' => 'text',
        ]));
    });
}

/** The lane worker sends what waits; the adapter's acceptance publishes `message.sent`. */
function laneSends(array $scene): void
{
    asTenant($scene['tenant'], fn (): int => app(LaneWorker::class)->processOnce(CarbonImmutable::now('UTC')));
}

/**
 * The relay, then the worker: every SLA job the relay queued and nobody ran yet.
 *
 * @return list<SlaLifecycleConsumer>
 */
function runSlaJobs(array $scene): array
{
    $before = Queue::pushed(SlaLifecycleConsumer::class)->count();
    asPlatformWorker(fn (): int => app(OutboxRelay::class)->relayBatch());
    /** @var list<SlaLifecycleConsumer> $jobs */
    $jobs = Queue::pushed(SlaLifecycleConsumer::class)->slice($before)->values()->all();
    foreach ($jobs as $job) {
        runSlaJob($scene, $job);
    }

    return $jobs;
}

function runSlaJob(array $scene, SlaLifecycleConsumer $job): void
{
    asTenant($scene['tenant'], fn (): mixed => app()->call([$job, 'handle']));
}

/** @return list<string> */
function liveClocks(array $scene): array
{
    return asTenant($scene['tenant'], fn (): array => DB::table('sla_instance_stages')
        ->join('sla_instances', 'sla_instances.id', '=', 'sla_instance_stages.instance_id')
        ->where('sla_instances.ticket_id', $scene['ticket']->identifier())
        ->whereNull('sla_instance_stages.cleared_at')
        ->orderBy('stage')->pluck('stage')->all());
}

function composerPost(array $scene, string $door, array $body): Illuminate\Testing\TestResponse
{
    return test()->actingAs($scene['agent'], 'staff')
        ->postJson('https://localhost/inbox/thread/'.$scene['conversation']->identifier().'/'.$door, $body)
        ->assertStatus(201);
}

it('an agent\'s public reply stops first_response and next_response, and only those', function (): void {
    $scene = replyClockScene();
    try {
        $messageId = composerPost($scene, 'reply', ['body' => '[FIXTURE] we are checking your deposit'])->json('message_id');
        runSlaJobs($scene);
        expect(liveClocks($scene))->toBe(['first_response', 'next_response', 'resolution'], 'a reply that is still waiting to be sent answers nobody');

        laneSends($scene);
        runSlaJobs($scene);

        asTenant($scene['tenant'], function () use ($messageId): void {
            $message = DB::table('messages')->where('id', $messageId)->first(['author_type', 'direction', 'delivery_state']);
            expect([$message->author_type, $message->direction, $message->delivery_state])->toBe(['agent', 'out', 'sent']);
        });
        expect(liveClocks($scene))->toBe(['resolution'], 'the agent answered and the reply clocks still run (Doc 12 FR-09)');
    } finally {
        cleanupTenants([$scene['tenant']->identifier()]);
    }
});

it('an internal note stops nothing — not by its own event, and not even if a message.sent named it', function (): void {
    $scene = replyClockScene();
    try {
        $noteId = composerPost($scene, 'note', ['body' => '[FIXTURE] finance is slow today'])->json('message_id');
        laneSends($scene);
        runSlaJobs($scene);
        expect(liveClocks($scene))->toBe(['first_response', 'next_response', 'resolution'], 'a note the customer never sees stopped a reply clock');

        // The note's author is `agent` too, so is_internal is all that keeps it out.
        asTenant($scene['tenant'], fn (): string => DB::transaction(fn (): string => app(EventPublisher::class)->publish('message.sent', [
            'tenant_id' => $scene['tenant']->identifier(), 'message_id' => $noteId, 'conversation_id' => $scene['conversation']->identifier(),
        ])));
        expect(runSlaJobs($scene))->toHaveCount(1)
            ->and(liveClocks($scene))->toBe(['first_response', 'next_response', 'resolution'], 'the consumer takes a note for a public reply');

        // The control: a public reply on the same ticket does stop them.
        composerPost($scene, 'reply', ['body' => '[FIXTURE] sorry for the wait']);
        laneSends($scene);
        runSlaJobs($scene);
        expect(liveClocks($scene))->toBe(['resolution']);
    } finally {
        cleanupTenants([$scene['tenant']->identifier()]);
    }
});

it('"send and resolve": the ticket is already resolved when the reply leaves, and the reply clocks stop all the same', function (): void {
    $scene = replyClockScene();
    try {
        $reply = composerPost($scene, 'reply', ['body' => '[FIXTURE] your deposit has arrived', 'then' => 'resolve']);
        expect($reply->json('transition.ok'))->toBeTrue();
        laneSends($scene);
        runSlaJobs($scene);

        expect(liveClocks($scene))->toBe([], 'a clock left running on a resolved ticket raises a false breach later');
    } finally {
        cleanupTenants([$scene['tenant']->identifier()]);
    }
});

it('C-09: the same message.sent delivered again does not stop the clock of a customer message written after that reply', function (): void {
    $scene = replyClockScene();
    try {
        composerPost($scene, 'reply', ['body' => '[FIXTURE] please send the receipt']);
        laneSends($scene);
        $sent = runSlaJobs($scene);
        expect(liveClocks($scene))->toBe(['resolution']);

        // A clock start is kept to the second (outbox.occurred_at), so "after the reply" needs a real second.
        DB::selectOne('SELECT pg_sleep(1.1)');
        customerWrites($scene);
        runSlaJobs($scene);
        expect(liveClocks($scene))->toBe(['next_response', 'resolution'], 'a new customer message starts next_response again (FR-09)');

        foreach ($sent as $job) {
            runSlaJob($scene, $job);
        }
        expect(liveClocks($scene))->toBe(['next_response', 'resolution'], 'an old reply answered a newer question');

        composerPost($scene, 'reply', ['body' => '[FIXTURE] thank you, received']);
        laneSends($scene);
        runSlaJobs($scene);
        expect(liveClocks($scene))->toBe(['resolution']);
    } finally {
        cleanupTenants([$scene['tenant']->identifier()]);
    }
});

it('Doc 06 FR-24: a message written before the ticket existed is not its first response, even when it is sent after', function (string $author): void {
    Queue::fake()->except([EnqueueOutboundLane::class]);
    [$tenant] = ticketFixture('open');
    activateTenant($tenant);
    registerFakeChannel();
    replyClockPolicy();
    $conversation = anotherConversation($tenant->identifier(), 'pre-ticket');
    commitFixtures();
    try {
        asTenant($tenant, fn () => app(ComposeOutbound::class)->compose($conversation, $author, null, 'text', '[FIXTURE] a person will answer you soon'));
        [$ticket] = asTenant($tenant, function () use ($tenant, $conversation): array {
            $created = inboxTicketRow($tenant->identifier(), $conversation);
            publishTicketCreated($tenant, $created[0]);

            return $created;
        });
        $scene = ['tenant' => $tenant, 'conversation' => $conversation, 'ticket' => $ticket];
        runSlaJobs($scene);
        laneSends($scene);
        runSlaJobs($scene);

        expect(liveClocks($scene))->toBe(['first_response', 'resolution'], 'FR-24 excludes pre-ticket messages');
    } finally {
        cleanupTenants([$tenant->identifier()]);
    }
})->with(['agent', 'ai']);

/**
 * A Telegram support account, a customer who wrote to it, and a ticket whose clocks run.
 *
 * @return array{tenant: Tenant, conversation: Conversation, ticket: Ticket, webhook: string, secret: string}
 */
function telegramReplyClockScene(): array
{
    config(['telegram.api_base' => 'http://mock-telegram:8081', 'telegram.webhook_base' => 'https://dev.fixture.example']);
    app()->forgetInstance(App\Domain\Telegram\Api\TelegramBotApi::class);
    app()->forgetInstance(App\Domain\Telegram\Api\TelegramApi::class);
    Http::delete('http://mock-telegram:8081/_recorded');
    Queue::fake()->except([RouteTelegramUpdate::class, NormalizeInbound::class]);

    $tenant = activateTenant(createTenant());
    bindTenant($tenant);
    replyClockPolicy();
    $registered = app(BotProvisioner::class)->register('8144038606:FAKECREDrrrrrrrrrrrrrrrrrrrrrrrrrr', 'business');
    DB::table('telegram_business_connections')->insert([
        'id' => (string) Str::uuid7(), 'tenant_id' => $tenant->identifier(), 'bot_id' => $registered['bot']->id,
        'connection_id' => 'fixture-conn-clock', 'account_user_id' => 900000300, 'account_name' => 'Fixture Account',
        'user_chat_id' => 900000300, 'state' => 'active', 'can_reply' => true,
    ]);
    commitFixtures();

    $scene = [
        'tenant' => $tenant,
        'webhook' => '/api/webhooks/telegram/'.Str::afterLast($registered['webhook_url'], '/'),
        'secret' => collect(Http::get('http://mock-telegram:8081/_recorded')->json('calls'))->where('method', 'setWebhook')->last()['params']['secret_token'],
    ];
    telegramWrites($scene, 'customer', 72001);
    $scene['conversation'] = asTenant($tenant, fn (): Conversation => Conversation::query()->sole());
    $scene['ticket'] = asTenant($tenant, function () use ($tenant, $scene): Ticket {
        [$ticket] = inboxTicketRow($tenant->identifier(), $scene['conversation']);
        publishTicketCreated($tenant, $ticket);

        return $ticket;
    });
    runSlaJobs($scene);
    telegramWrites($scene, 'customer', 72002);
    runSlaJobs($scene);
    expect(liveClocks($scene))->toBe(['first_response', 'next_response', 'resolution'], 'fixture failed: the clocks are not running');

    return $scene;
}

/** One message in the private chat, through the webhook door, typed by the customer or by the account owner on the phone. */
function telegramWrites(array $scene, string $who, int $messageId): void
{
    test()->postJson($scene['webhook'], [
        'update_id' => 960000000 + $messageId,
        'business_message' => [
            'message_id' => $messageId, 'date' => 1754700000, 'text' => '[FIXTURE] message '.$messageId,
            'business_connection_id' => 'fixture-conn-clock',
            'from' => ['id' => $who === 'owner' ? 900000300 : 900000400, 'is_bot' => false, 'first_name' => 'Fixture'],
            'chat' => ['id' => 900000400, 'type' => 'private', 'first_name' => 'Fixture'],
        ],
    ], ['X-Telegram-Bot-Api-Secret-Token' => $scene['secret']])->assertStatus(202);

    $author = asTenant($scene['tenant'], fn (): mixed => DB::table('messages')->where('external_message_id', (string) $messageId)->value('author_type'));
    expect($author)->toBe($who === 'owner' ? 'agent' : 'customer');
}

it('owner ruling 2026-12-28: a reply typed on the PHONE stops both reply clocks and starts none; the customer\'s next message starts next_response again', function (): void {
    $scene = telegramReplyClockScene();
    try {
        telegramWrites($scene, 'owner', 72003);
        $phone = runSlaJobs($scene);
        expect(liveClocks($scene))->toBe(['resolution'], 'the owner answered from the phone and the reply clocks still run');

        telegramWrites($scene, 'owner', 72004);
        runSlaJobs($scene);
        expect(liveClocks($scene))->toBe(['resolution'], 'the owner\'s own message started an "answer the customer" clock');

        DB::selectOne('SELECT pg_sleep(1.1)'); // a clock start is kept to the second
        telegramWrites($scene, 'customer', 72005);
        runSlaJobs($scene);
        foreach ($phone as $job) {
            runSlaJob($scene, $job); // C-09: the old phone reply delivered again
        }
        expect(liveClocks($scene))->toBe(['next_response', 'resolution'], 'a new customer message must wait for a new answer');
    } finally {
        cleanupTenants([$scene['tenant']->identifier()]);
    }
});
