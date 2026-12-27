<?php

declare(strict_types=1);

use App\Domain\Ai\Guards\FixturesOnlyEgress;
use App\Domain\Ai\Pipeline\InboundClassification;
use App\Domain\Ai\Providers\FakeDriver;
use App\Domain\Ai\Providers\ProviderRegistry;
use App\Domain\Ai\Providers\ProviderResponse;
use App\Domain\Conversations\Adapters\AdapterRegistry;
use App\Domain\Conversations\Outbound\LaneWorker;
use App\Domain\Conversations\Presence\TypingSignals;
use App\Domain\Conversations\Revisions\MessageEditing;
use App\Domain\Telegram\Bots\BotProvisioner;
use App\Domain\Telegram\TelegramAdapter;
use App\Jobs\Ai\ClassifyInboundMessage;
use App\Jobs\Conversations\ConfirmBatchTail;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\TelegramBot;
use App\Models\Ticket;
use App\Models\User;
use App\Providers\TelegramServiceProvider;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| Doc 05 T-02/FR-16/FR-19 — THE WHOLE ROUNDTRIP, with nothing faked but Telegram
|--------------------------------------------------------------------------
|
| Customer message in → ticket → agent reply out → `sent`, by the CORRECT bot.
|
| Every earlier suite proved one half: OutboundSendTest hands the adapter a
| token directly, LaneFifoTest runs the lane over a fake adapter. The seam
| between them — the lane telling the REAL adapter which bot to use — had no
| test, and it was broken: every Telegram reply ended credentials_unavailable.
|
| So here the LaneWorker, the AdapterRegistry entry, the token lookup and the
| HTTP client are the production ones, wired by the production provider. Only
| api.telegram.org is replaced, by mock-telegram. Each tenant also holds a
| DECOY bot: "a bot answered" is not the claim, "the right bot answered" is.
*/

const ROUNDTRIP_TOKEN = '8144038606:FAKECREDrrrrrrrrrrrrrrrrrrrrrrrrrr';
const ROUNDTRIP_DECOY_TOKEN = '8144038699:FAKECREDdddddddddddddddddddddddddd';
const ROUNDTRIP_CHAT = 900000777;

/** @return array{key: string, secret: string, bot: TelegramBot} */
function roundtripScene(string $mode): array
{
    config([
        'telegram.api_base' => 'http://mock-telegram:8081',
        'telegram.webhook_base' => 'https://dev.fixture.example',
    ]);

    // The provider wired its adapter at boot, against api.telegram.org. Run the
    // SAME provider code again over the mock origin — the registration under test
    // is production's own, never a copy written here.
    foreach ([
        App\Domain\Telegram\Api\TelegramBotApi::class,
        App\Domain\Telegram\Api\TelegramApi::class,
        AdapterRegistry::class,
        App\Domain\Conversations\Inbound\InboundAuthorResolvers::class,
        App\Domain\Conversations\Media\SourceUrlResolvers::class,
    ] as $singleton) {
        app()->forgetInstance($singleton);
    }
    (new TelegramServiceProvider(app()))->boot();
    expect(app(AdapterRegistry::class)->adapter('telegram'))->toBeInstanceOf(TelegramAdapter::class);

    Http::delete('http://mock-telegram:8081/_recorded');
    Cache::flush();
    // Runs inline under the sync driver and clears the tenant context mid-job —
    // the InboundPipelineTest reasoning, verbatim.
    Queue::fake([ConfirmBatchTail::class]);

    $tenant = activateTenant(createTenant());
    bindTenant($tenant);

    TelegramBot::query()->create([
        'telegram_bot_id' => 8144038699, 'username' => 'fixture_decoy_bot', 'display_name' => 'Fixture Decoy',
        'bot_token' => ROUNDTRIP_DECOY_TOKEN, 'mode' => 'hybrid',
    ]);

    $result = app(BotProvisioner::class)->register(ROUNDTRIP_TOKEN, $mode);
    $secret = collect(roundtripCalls('setWebhook'))->last()['params']['secret_token'];
    roundtripConnection($result['bot'], 'fixture-conn-rt-1');

    // The classifier's answer; the chatbot itself is off (no published config),
    // so the message goes to a person — the conservative MVP posture.
    $driver = new FakeDriver(new FixturesOnlyEgress);
    $driver->queue(new ProviderResponse((string) json_encode(['intent' => 'deposits', 'sentiment' => 0, 'urgency' => 1, 'spam' => 0.0, 'rg_risk' => 0.05, 'confidence' => 0.8]), 10, 10));
    app(ProviderRegistry::class)->swap('fake-roundtrip', $driver);
    config(['ai.default_routing.fast' => [['provider' => 'fake-roundtrip', 'model' => 'm']]]);

    return ['key' => Str::afterLast($result['webhook_url'], '/'), 'secret' => $secret, 'bot' => $result['bot']];
}

function roundtripConnection(TelegramBot $bot, string $connectionId): void
{
    DB::table('telegram_business_connections')->insert([
        'id' => (string) Str::uuid7(), 'tenant_id' => $bot->tenant_id, 'bot_id' => $bot->id,
        'connection_id' => $connectionId, 'account_user_id' => 900000100, 'account_name' => 'Fixture Account',
        'user_chat_id' => 900000100, 'state' => 'active', 'can_reply' => true,
    ]);
}

/** @return list<array{token: string, method: string, params: array<string, mixed>}> */
function roundtripCalls(string $method): array
{
    $calls = Http::get('http://mock-telegram:8081/_recorded')->json('calls');

    return array_values(array_filter($calls, static fn (array $call): bool => $call['method'] === $method));
}

/** The customer writes, through the real webhook door. $connectionId null = direct mode. */
function roundtripInbound(array $ctx, int $messageId, string $text, ?string $connectionId): Conversation
{
    $message = [
        'message_id' => $messageId, 'date' => 1754700000, 'text' => $text,
        'from' => ['id' => ROUNDTRIP_CHAT, 'is_bot' => false, 'first_name' => 'Fixture', 'username' => 'fixture_roundtrip'],
        'chat' => ['id' => ROUNDTRIP_CHAT, 'type' => 'private'],
    ];

    test()->postJson('/api/webhooks/telegram/'.$ctx['key'], [
        'update_id' => 940000000 + $messageId,
        ...($connectionId === null
            ? ['message' => $message]
            : ['business_message' => $message + ['business_connection_id' => $connectionId]]),
    ], ['X-Telegram-Bot-Api-Secret-Token' => $ctx['secret']])->assertStatus(202);
    bindTenant($ctx['bot']->tenant_id);

    return Conversation::query()->where('channel_ref_id', $ctx['bot']->id)->sole();
}

/** The real event → the real handoff path → the ticket, on the agent's list. */
function roundtripTicket(array $ctx, Conversation $conversation): Ticket
{
    expect(Ticket::query()->count())->toBe(0);

    (new ClassifyInboundMessage(relayOutboxRow('message.received')))->handle(app(InboundClassification::class));
    bindTenant($ctx['bot']->tenant_id);
    runListProjector(relayOutboxRow('ticket.created'));

    return Ticket::query()->where('conversation_id', $conversation->identifier())->sole();
}

/** One worker cycle: one attempt for this lane. */
function roundtripCycle(): int
{
    return app(LaneWorker::class)->processOnce(CarbonImmutable::now('UTC'));
}

/** The agent replies, through the real composer door. */
function roundtripReply(array $ctx, User $agent, Conversation $conversation, string $body): Message
{
    $response = test()->actingAs($agent, 'staff')
        ->postJson('https://localhost/inbox/thread/'.$conversation->identifier().'/reply', ['body' => $body]);
    $response->assertStatus(201);
    bindTenant($ctx['bot']->tenant_id);

    return Message::query()->findOrFail($response->json('message_id'));
}

function roundtripAgent(): User
{
    $agent = inboxScopedActor('All', 'Fixture Roundtrip Agent');

    return grantPermissions($agent, ['tickets.view', 'conversations.view', 'views.manage', 'tickets.reply', 'telegram.message.delete'], 'Fixture Roundtrip Role');
}

dataset('both telegram modes', [
    'direct' => ['direct', null],
    'business' => ['business', 'fixture-conn-rt-1'],
]);

it('customer message in → ticket created → agent reply out → sent, by the bot the customer wrote to', function (string $mode, ?string $connectionId): void {
    $ctx = roundtripScene($mode);

    $conversation = roundtripInbound($ctx, 61001, '[FIXTURE] my deposit has not arrived', $connectionId);
    expect($conversation->business_connection_id)->toBe($connectionId, 'the line the customer wrote on was not remembered — the reply cannot leave on it');

    $ticket = roundtripTicket($ctx, $conversation);
    expect($conversation->refresh()->open_ticket_id)->toBe($ticket->identifier());

    $reply = roundtripReply($ctx, roundtripAgent(), $conversation, 'Hello, I am checking this for you.');
    expect($reply->delivery_state)->toBe('queued');

    // Two rows wait in the lane, in order: the handoff notice, then the reply.
    expect(roundtripCycle())->toBe(1)->and(roundtripCycle())->toBe(1);

    $reply->refresh();
    expect($reply->delivery_state)->toBe('sent', 'the reply did not reach Telegram: '.json_encode($reply->delivery_error))
        ->and($reply->delivery_error)->toBeNull()
        ->and(Message::query()->where('direction', 'out')->where('delivery_state', '!=', 'sent')->count())->toBe(0);

    $sends = roundtripCalls('sendMessage');
    expect($sends)->toHaveCount(2)
        ->and($sends[1]['params']['text'])->toBe('Hello, I am checking this for you.')
        ->and($reply->external_message_id)->toBe('1001', 'mock-telegram numbers sends 1000, 1001 — the row must hold the id Telegram returned');

    foreach ($sends as $send) {
        expect($send['token'])->toBe(ROUNDTRIP_TOKEN, 'the WRONG BOT answered the customer')
            ->and($send['params']['chat_id'])->toBe((string) ROUNDTRIP_CHAT)
            ->and($send['params']['business_connection_id'] ?? null)->toBe($connectionId);
    }
})->with('both telegram modes');

it('FR-16: a reply longer than Telegram takes leaves as part 1, 2, 3 — in order, on the same bot and line', function (string $mode, ?string $connectionId): void {
    $ctx = roundtripScene($mode);
    $conversation = roundtripInbound($ctx, 61010, '[FIXTURE] please explain the rules', $connectionId);
    roundtripTicket($ctx, $conversation);
    roundtripCycle(); // the handoff notice

    $body = trim(str_repeat('rules word ', 1000)); // 10,999 characters
    $first = roundtripReply($ctx, roundtripAgent(), $conversation, $body);
    Cache::flush(); // a full per-chat bucket: three sends in one burst
    expect([roundtripCycle(), roundtripCycle(), roundtripCycle()])->toBe([1, 1, 1]);

    $sends = array_slice(roundtripCalls('sendMessage'), 1);
    $text = '';
    foreach ($sends as $i => $send) {
        $annotation = sprintf("\n\n(part %d/3)", $i + 1);
        expect($send['params']['text'])->toEndWith($annotation)
            ->and(mb_strlen($send['params']['text']))->toBeLessThanOrEqual(4096)
            ->and($send['token'])->toBe(ROUNDTRIP_TOKEN)
            ->and($send['params']['business_connection_id'] ?? null)->toBe($connectionId);
        $text .= ' '.substr($send['params']['text'], 0, -strlen($annotation));
    }
    expect($sends)->toHaveCount(3)
        ->and(trim($text))->toBe($body)
        ->and($first->refresh()->delivery_state)->toBe('sent')
        ->and(Message::query()->where('direction', 'out')->where('delivery_state', '!=', 'sent')->count())->toBe(0);
})->with('both telegram modes');

it('edit, delete and typing act through the same bot and the same line', function (string $mode, ?string $connectionId): void {
    $ctx = roundtripScene($mode);
    $agent = roundtripAgent();
    $conversation = roundtripInbound($ctx, 61002, '[FIXTURE] hello', $connectionId);
    roundtripTicket($ctx, $conversation);
    roundtripCycle(); // the handoff notice: message 1000
    $reply = roundtripReply($ctx, $agent, $conversation, 'first wording');
    roundtripCycle();
    $reply->refresh();
    expect($reply->delivery_state)->toBe('sent')->and($reply->external_message_id)->toBe('1001');

    app(TypingSignals::class)->staffComposing($conversation);
    app(MessageEditing::class)->staffEdit($reply, $agent, 'better wording');
    app(MessageEditing::class)->staffDelete($reply->refresh(), $agent);

    $line = $connectionId === null ? [] : ['business_connection_id' => $connectionId];
    $chat = (string) ROUNDTRIP_CHAT;
    $expected = [
        'sendChatAction' => ['chat_id' => $chat, 'action' => 'typing'] + $line,
        'editMessageText' => ['chat_id' => $chat, 'message_id' => 1001, 'text' => 'better wording'] + $line,
        // Telegram deletes a business message through its own method.
        ...($connectionId === null
            ? ['deleteMessage' => ['chat_id' => $chat, 'message_id' => 1001]]
            : ['deleteBusinessMessages' => $line + ['message_ids' => [1001]]]),
    ];

    foreach ($expected as $method => $params) {
        $calls = roundtripCalls($method);
        expect($calls)->toHaveCount(1, "{$method} never reached Telegram")
            ->and($calls[0]['token'])->toBe(ROUNDTRIP_TOKEN)
            ->and($calls[0]['params'])->toEqual($params);
    }
})->with('both telegram modes');

it('a support account that reconnects under a new connection id is answered on the NEW line', function (): void {
    $ctx = roundtripScene('business');
    $agent = roundtripAgent();
    roundtripTicket($ctx, roundtripInbound($ctx, 61003, '[FIXTURE] before the reconnect', 'fixture-conn-rt-1'));
    roundtripCycle();
    roundtripConnection($ctx['bot'], 'fixture-conn-rt-2');
    $conversation = roundtripInbound($ctx, 61004, '[FIXTURE] after the reconnect', 'fixture-conn-rt-2');

    roundtripReply($ctx, $agent, $conversation, 'still here');
    roundtripCycle();

    expect(array_map(static fn (array $call): mixed => $call['params']['business_connection_id'], roundtripCalls('sendMessage')))
        ->toBe(['fixture-conn-rt-1', 'fixture-conn-rt-2']);
});

it('FS-03: a bot with no stored token waits as retryable credentials_unavailable — another bot never answers in its place', function (): void {
    $ctx = roundtripScene('direct');
    $conversation = roundtripInbound($ctx, 61005, '[FIXTURE] hello', null);
    roundtripTicket($ctx, $conversation);
    roundtripCycle();
    $reply = roundtripReply($ctx, roundtripAgent(), $conversation, 'anyone there?');
    DB::table('telegram_bots')->where('id', $ctx['bot']->id)->update(['bot_token' => null]);

    roundtripCycle();

    expect($reply->refresh()->delivery_state)->toBe('failed_retryable')
        ->and($reply->delivery_error['reason'])->toBe('credentials_unavailable')
        ->and(roundtripCalls('sendMessage'))->toHaveCount(1, 'only the earlier handoff notice — nothing may be sent without the right bot');
});
