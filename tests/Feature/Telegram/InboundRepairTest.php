<?php

declare(strict_types=1);

use App\Domain\Conversations\Inbound\DeadLetters;
use App\Domain\Telegram\Bots\BotProvisioner;
use App\Domain\Telegram\Connections\ConnectionLifecycle;
use App\Jobs\Conversations\ConfirmBatchTail;
use App\Jobs\Conversations\NormalizeInbound;
use App\Jobs\Telegram\RouteTelegramUpdate;
use App\Models\Message;
use App\Models\MessageDeadLetter;
use App\Models\TelegramBot;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/*
|--------------------------------------------------------------------------
| A customer message must not get lost between Telegram and the thread
| (Doc 05 FR-07…12, EC-03, SEC-04 · Doc 04 FR-21, FS-05)
|--------------------------------------------------------------------------
|
| Every case here was a real way to lose one: a paused line, a content kind
| nobody mapped, a message number another chat had already used, a first step
| that was tried once.
*/

const REPAIR_OWNER = 800900;

function repairBot(): TelegramBot
{
    config(['telegram.api_base' => 'http://mock-telegram:8081', 'telegram.webhook_base' => 'https://dev.fixture.example']);
    app()->forgetInstance(App\Domain\Telegram\Api\TelegramBotApi::class);
    app()->forgetInstance(App\Domain\Telegram\Api\TelegramApi::class);
    Http::delete('http://mock-telegram:8081/_recorded');
    Queue::fake([ConfirmBatchTail::class]);

    $tenant = createTenant();
    activateTenant($tenant);
    bindTenant($tenant);

    return app(BotProvisioner::class)->register('8144038606:FAKECREDrepairrepairrepairrepairrep', 'hybrid')['bot'];
}

/** @param array<string, mixed> $update */
function repairRoute(TelegramBot $bot, array $update): void
{
    RouteTelegramUpdate::dispatch($bot->id, ['update_id' => random_int(1, 999_999_999)] + $update);
    bindTenant($bot->tenant_id);
}

/** @return array<string, mixed> */
function repairGrant(bool $canReply = true, bool $enabled = true, string $connection = 'conn-repair-1', int $owner = REPAIR_OWNER): array
{
    return [
        'id' => $connection,
        'user' => ['id' => $owner, 'is_bot' => false, 'first_name' => 'Support', 'username' => 'fixture_support'],
        'user_chat_id' => $owner,
        'date' => 1754700000,
        'is_enabled' => $enabled,
        'can_reply' => $canReply,
        'rights' => ['can_reply' => $canReply],
    ];
}

/** A staff reply that Telegram accepted as message $number, sent by the real lane. */
function repairReply(string $conversationId, string $number): Message
{
    $conversation = App\Models\Conversation::query()->findOrFail($conversationId);
    $reply = app(App\Domain\Conversations\Storage\MessageRepository::class)->persistOutbound($conversation, 'agent', (string) User::factory()->create()->getKey(), 'text', 'staff reply');
    app(App\Domain\Conversations\Storage\MessageRepository::class)->recordExternalMessageId($reply, $number, $conversation);

    return $reply;
}

/** An account the admin has confirmed: it is active. */
function repairConfirmed(TelegramBot $bot, string $connection = 'conn-repair-1', int $owner = REPAIR_OWNER): void
{
    app(ConnectionLifecycle::class)->applyUpdate($bot->id, repairGrant(connection: $connection, owner: $owner));
    app(ConnectionLifecycle::class)->confirm($connection, (string) User::factory()->create()->getKey());
    bindTenant($bot->tenant_id);
}

/**
 * @param  array<string, mixed>  $content
 * @return array<string, mixed>
 */
function repairMessage(array $content, int $chat = 555, int $number = 7001, ?string $connection = null): array
{
    return ($connection === null ? [] : ['business_connection_id' => $connection]) + [
        'message_id' => $number,
        'from' => ['id' => $chat, 'is_bot' => false, 'first_name' => 'Player'],
        'chat' => ['id' => $chat, 'type' => 'private'],
        'date' => 1754700000,
    ] + $content;
}

function repairState(string $connection = 'conn-repair-1'): mixed
{
    return DB::table('telegram_business_connections')->where('connection_id', $connection)->value('state');
}

// ── 1. A paused connection ───────────────────────────────────────────────────

it('EC-03: a PAUSED connection that an admin confirmed still takes in customer messages', function (): void {
    $bot = repairBot();
    repairConfirmed($bot);
    app(ConnectionLifecycle::class)->applyUpdate($bot->id, repairGrant(canReply: false));
    expect(repairState())->toBe('paused');

    repairRoute($bot, ['business_message' => repairMessage(['text' => 'are you there?'], connection: 'conn-repair-1')]);

    expect(Message::query()->where('direction', 'in')->pluck('body')->all())->toBe(['are you there?']);
});

it('SEC-04: a paused connection that nobody ever confirmed does NOT take in messages, and neither do pending and revoked', function (): void {
    $bot = repairBot();
    $lifecycle = app(ConnectionLifecycle::class);

    // A read-only grant is saved as paused before any admin has seen the account (EC-03).
    $lifecycle->applyUpdate($bot->id, repairGrant(canReply: false));
    expect(repairState())->toBe('paused');
    repairRoute($bot, ['business_message' => repairMessage(['text' => 'to a stranger'], number: 1, connection: 'conn-repair-1')]);

    $lifecycle->applyUpdate($bot->id, repairGrant());
    expect(repairState())->toBe('pending');
    repairRoute($bot, ['business_message' => repairMessage(['text' => 'still a stranger'], number: 2, connection: 'conn-repair-1')]);

    repairConfirmed($bot, 'conn-repair-2', 800901);
    $lifecycle->applyUpdate($bot->id, repairGrant(enabled: false, connection: 'conn-repair-2', owner: 800901));
    expect(repairState('conn-repair-2'))->toBe('revoked');
    repairRoute($bot, ['business_message' => repairMessage(['text' => 'to a gone line'], number: 3, connection: 'conn-repair-2')]);

    expect(Message::query()->count())->toBe(0)
        ->and(DB::table('conversations')->count())->toBe(0);
});

// ── 2. Content without a mapping ─────────────────────────────────────────────

dataset('readable content', [
    'contact' => [['contact' => ['phone_number' => '+251-900001234', 'first_name' => 'Fixture', 'last_name' => 'Friend', 'user_id' => 555]], 'Contact: Fixture Friend, +251-900001234'],
    'location' => [['location' => ['latitude' => 9.0108, 'longitude' => 38.7613]], 'Location: 9.0108, 38.7613'],
    'live location' => [['location' => ['latitude' => 9.0108, 'longitude' => 38.7613, 'live_period' => 900]], 'Live location: 9.0108, 38.7613'],
    // Telegram sends a venue WITH a location beside it: the name must win.
    'venue' => [['venue' => ['title' => 'Fixture Cafe', 'address' => 'Bole Road', 'location' => ['latitude' => 9.01, 'longitude' => 38.76]], 'location' => ['latitude' => 9.01, 'longitude' => 38.76]], 'Place: Fixture Cafe, Bole Road, 9.01, 38.76'],
    'poll' => [['poll' => ['id' => '1', 'question' => 'Which game?', 'options' => [['text' => 'Football', 'voter_count' => 0], ['text' => 'Tennis', 'voter_count' => 0]]]], 'Poll: Which game? (Football / Tennis)'],
    'dice' => [['dice' => ['emoji' => '🎯', 'value' => 6]], 'Game throw: 🎯 6'],
    'checklist' => [['checklist' => ['title' => 'My list', 'tasks' => [['id' => 1, 'text' => 'one'], ['id' => 2, 'text' => 'two']]]], 'Checklist: My list (one / two)'],
    'story' => [['story' => ['id' => 4, 'chat' => ['id' => 555, 'type' => 'private']]], 'A shared story. It can only be seen in Telegram.'],
    'something newer than this code' => [['hologram' => ['file_id' => 'x']], 'This message has content that can only be seen in Telegram.'],
    'unknown content with a caption' => [['paid_media' => ['star_count' => 1, 'paid_media' => []], 'caption' => 'look at this'], 'This message has content that can only be seen in Telegram. look at this'],
]);

it('content Doc 05 maps to nothing arrives as one readable line, not on the dead-letter page', function (array $content, string $line): void {
    $bot = repairBot();

    repairRoute($bot, ['message' => repairMessage($content)]);

    $message = Message::query()->where('direction', 'in')->first();
    expect($message?->body)->toBe($line)
        ->and($message?->kind)->toBe('text')
        ->and(MessageDeadLetter::query()->count())->toBe(0);
})->with('readable content');

it('a long caption is kept whole, as it is for a photo', function (): void {
    $bot = repairBot();
    $caption = trim(str_repeat("my deposit did not arrive\n", 30));
    repairRoute($bot, ['message' => repairMessage(['paid_media' => ['star_count' => 1], 'caption' => $caption])]);

    expect(Message::query()->sole()->body)->toEndWith($caption);
});

it('N-06: a contact card is plain text — it is never marked as verified and changes nothing about the customer', function (): void {
    $bot = repairBot();

    repairRoute($bot, ['message' => repairMessage(['contact' => ['phone_number' => '+251-900001234', 'first_name' => 'Player', 'user_id' => 555]])]);

    $message = Message::query()->firstOrFail();
    expect(json_encode($message->getAttributes()))->not->toContain('verif')
        ->and(json_encode($message->getAttribute('channel_meta')))->not->toContain('900001234')
        ->and((string) json_encode(DB::table('customers')->get()))->not->toContain('900001234');
});

it('C-08: the line is written in the default language of the company', function (): void {
    $bot = repairBot();
    app(App\Support\Settings\SettingsRepository::class)->set('tenant.default_language', 'am');

    repairRoute($bot, ['message' => repairMessage(['location' => ['latitude' => 9.01, 'longitude' => 38.76]])]);

    expect(Message::query()->firstOrFail()->body)->toBe((string) __('telegram.content.location', ['details' => '9.01, 38.76'], 'am'))
        ->and(Message::query()->firstOrFail()->body)->not->toContain('Location');
});

it('a contact name cannot break out of its line', function (): void {
    $bot = repairBot();

    repairRoute($bot, ['message' => repairMessage(['contact' => ['phone_number' => '+251-900001234', 'first_name' => "Fixture\n\n:details\tFriend", 'last_name' => str_repeat('x', 5000)]])]);

    $body = (string) Message::query()->firstOrFail()->body;
    expect($body)->toStartWith('Contact: Fixture :details Friend xxx')
        ->and($body)->toContain('+251-900001234')
        ->and($body)->not->toContain("\n")
        ->and(mb_strlen($body))->toBeLessThan(1000);
});

it('a service message is not customer content: no message, no conversation, no dead letter', function (array $content): void {
    $bot = repairBot();

    repairRoute($bot, ['message' => repairMessage($content)]);

    expect(Message::query()->count())->toBe(0)
        ->and(DB::table('conversations')->count())->toBe(0)
        ->and(MessageDeadLetter::query()->count())->toBe(0);
})->with([
    'pinned message' => [['pinned_message' => ['message_id' => 3, 'date' => 0, 'chat' => ['id' => 555, 'type' => 'private']]]],
    'member joined' => [['new_chat_members' => [['id' => 556, 'is_bot' => false, 'first_name' => 'New']]]],
    'auto-delete timer' => [['message_auto_delete_timer_changed' => ['message_auto_delete_time' => 86400]]],
    'chat background' => [['chat_background_set' => ['type' => ['type' => 'fill']]]],
]);

// ── 3. Edits and deletes look inside one conversation ────────────────────────

it('FR-21: the same message number in ANOTHER chat is a new message, not an edit', function (): void {
    $bot = repairBot();

    repairRoute($bot, ['message' => repairMessage(['text' => 'from A'], chat: 555, number: 42)]);
    repairRoute($bot, ['message' => repairMessage(['text' => 'from B'], chat: 556, number: 42)]);

    expect(Message::query()->orderBy('id')->pluck('body')->all())->toBe(['from A', 'from B'])
        ->and(DB::table('message_revisions')->count())->toBe(0);
});

it('FR-21: the same number on another support account in the SAME chat is a new message too', function (): void {
    $bot = repairBot();
    repairConfirmed($bot, 'conn-repair-1', 800900);
    repairConfirmed($bot, 'conn-repair-2', 800901);

    repairRoute($bot, ['business_message' => repairMessage(['text' => 'to account one'], number: 42, connection: 'conn-repair-1')]);
    repairRoute($bot, ['business_message' => repairMessage(['text' => 'to account two'], number: 42, connection: 'conn-repair-2')]);

    expect(Message::query()->orderBy('id')->pluck('body')->all())->toBe(['to account one', 'to account two']);
});

it('FR-12: an edit still edits, in its own chat only', function (): void {
    $bot = repairBot();
    repairRoute($bot, ['message' => repairMessage(['text' => 'from A'], chat: 555, number: 42)]);
    repairRoute($bot, ['message' => repairMessage(['text' => 'from B'], chat: 556, number: 42)]);

    repairRoute($bot, ['edited_message' => repairMessage(['text' => 'from B, corrected'], chat: 556, number: 42)]);

    expect(Message::query()->orderBy('id')->pluck('body')->all())->toBe(['from A', 'from B, corrected'])
        ->and(DB::table('message_revisions')->count())->toBe(1);
});

it('FR-21: a message that is tried again late never puts old text back over a newer edit', function (): void {
    $bot = repairBot();

    // The original failed once and waits; the customer corrects it twice in the meantime.
    repairRoute($bot, ['edited_message' => ['edit_date' => 1754700200] + repairMessage(['text' => 'send 50'], number: 42)]);
    repairRoute($bot, ['message' => repairMessage(['text' => 'send 500'], number: 42)]);
    repairRoute($bot, ['edited_message' => ['edit_date' => 1754700100] + repairMessage(['text' => 'send 5000'], number: 42)]);
    expect(Message::query()->pluck('body')->all())->toBe(['send 50'])
        ->and(Message::query()->sole()->getAttribute('edited_at'))->not->toBeNull('the agent must see that it was edited');

    repairRoute($bot, ['edited_message' => ['edit_date' => 1754700300] + repairMessage(['text' => 'send 60'], number: 42)]);
    repairRoute($bot, ['edited_message' => ['edit_date' => 1754700200] + repairMessage(['text' => 'send 50'], number: 42)]);
    repairRoute($bot, ['message' => repairMessage(['text' => 'send 500'], number: 42)]);
    // BR-03: every version is kept for a dispute, once.
    expect(Message::query()->pluck('body')->all())->toBe(['send 60'])
        ->and(DB::table('message_revisions')->orderBy('id')->pluck('prior_body')->all())->toBe(['send 500', 'send 5000', 'send 50']);
});

it('FR-21: a customer message never replaces a staff reply that went out on another support account', function (): void {
    $bot = repairBot();
    repairConfirmed($bot);
    repairConfirmed($bot, 'conn-repair-2', 800901);
    repairRoute($bot, ['business_message' => repairMessage(['text' => 'hello one'], number: 10, connection: 'conn-repair-1')]);

    $reply = repairReply(Message::query()->sole()->conversation_id, '43');
    // The other account, and the bot itself, count their own messages: both get to 43 too.
    repairRoute($bot, ['business_message' => repairMessage(['text' => 'hello two'], number: 43, connection: 'conn-repair-2')]);
    repairRoute($bot, ['message' => repairMessage(['text' => 'hello bot'], number: 43)]);

    expect(Message::query()->orderBy('id')->pluck('body')->all())->toBe(['hello one', 'staff reply', 'hello two', 'hello bot']);

    // On its own account the reply can still be corrected from the owner's phone.
    repairRoute($bot, ['edited_business_message' => ['edit_date' => 1754700200, 'from' => ['id' => REPAIR_OWNER, 'is_bot' => false, 'first_name' => 'Support']]
        + repairMessage(['text' => 'staff reply, corrected'], number: 43, connection: 'conn-repair-1')]);
    expect($reply->refresh()->body)->toBe('staff reply, corrected');
});

it('FR-12: after a reconnect an edit still edits the old message, and creates no second one', function (): void {
    $bot = repairBot();
    repairConfirmed($bot);
    repairRoute($bot, ['business_message' => repairMessage(['text' => 'send 500'], number: 42, connection: 'conn-repair-1')]);
    app(ConnectionLifecycle::class)->applyUpdate($bot->id, repairGrant(enabled: false));
    repairConfirmed($bot, 'conn-repair-new');

    repairRoute($bot, ['edited_business_message' => ['edit_date' => 1754700200] + repairMessage(['text' => 'send 50'], number: 42, connection: 'conn-repair-new')]);

    expect(Message::query()->pluck('body')->all())->toBe(['send 50']);
});

it('FR-12: a delete marks the message of ITS chat, never the same number in another chat', function (): void {
    $bot = repairBot();
    repairConfirmed($bot);
    foreach ([555 => 'from A', 556 => 'from B'] as $chat => $text) {
        repairRoute($bot, ['business_message' => repairMessage(['text' => $text], chat: $chat, number: 42, connection: 'conn-repair-1')]);
    }

    repairRoute($bot, ['deleted_business_messages' => [
        'business_connection_id' => 'conn-repair-1', 'chat' => ['id' => 556, 'type' => 'private'], 'message_ids' => [42],
    ]]);

    expect(Message::query()->whereNotNull('deleted_at')->pluck('body')->all())->toBe(['from B']);
});

it('FR-12: a delete still finds its message after the same account reconnected under a new connection id', function (): void {
    $bot = repairBot();
    repairConfirmed($bot);
    repairRoute($bot, ['business_message' => repairMessage(['text' => 'before'], number: 42, connection: 'conn-repair-1')]);
    app(ConnectionLifecycle::class)->applyUpdate($bot->id, repairGrant(enabled: false));
    repairConfirmed($bot, 'conn-repair-new');

    repairRoute($bot, ['deleted_business_messages' => [
        'business_connection_id' => 'conn-repair-new', 'chat' => ['id' => 555, 'type' => 'private'], 'message_ids' => [42],
    ]]);

    expect(Message::query()->firstOrFail()->getAttribute('deleted_at'))->not->toBeNull();
});

// ── 4. The first step is tried again, and a final failure is kept ────────────

it('FS-05: both inbound steps are tried three times with growing pauses', function (): void {
    foreach ([new RouteTelegramUpdate('bot', []), new NormalizeInbound('telegram', 'bot', [])] as $job) {
        $pauses = property_exists($job, 'backoff') ? $job->backoff : [];
        $growing = $pauses;
        sort($growing);

        expect(property_exists($job, 'tries') ? $job->tries : 1)->toBe(3, $job::class)
            ->and($pauses)->toHaveCount(2, $job::class.' does not wait between its tries')
            ->and($pauses)->toBe($growing)
            ->and($pauses[0])->toBeGreaterThan(0)
            ->and($pauses[1])->toBeGreaterThanOrEqual(120, $job::class.': a database restart can take longer than half a minute');
    }
});

it('FS-05: an update whose FIRST step keeps failing is parked with its full payload, and re-drive runs the first step again', function (): void {
    $bot = repairBot();
    repairConfirmed($bot);
    $update = ['update_id' => 777, 'business_message' => repairMessage(['text' => 'do not lose me'], connection: 'conn-repair-1')];

    // What the worker does after the last try.
    $job = new RouteTelegramUpdate($bot->id, $update, '2026-01-02 03:04:05+00');
    expect(method_exists($job, 'failed'))->toBeTrue('the first step has no failure handler — the message would be gone');
    $job->failed(new RuntimeException('database away'));
    bindTenant($bot->tenant_id);

    $letter = MessageDeadLetter::query()->sole();
    expect($letter->channel)->toBe('telegram')
        ->and($letter->channel_ref_id)->toBe($bot->id)
        ->and($letter->error_message)->toBe('database away')
        ->and($letter->payload['update'])->toEqual($update)
        ->and(RouteTelegramUpdate::fromParked($bot->id, $letter->payload)->receivedAt)->toBe('2026-01-02 03:04:05+00')
        ->and(Message::query()->count())->toBe(0);

    $operator = grantPermissions(User::factory()->create(), ['tickets.reply'], 'Repair Operator');
    app(DeadLetters::class)->redrive($letter->identifier(), $operator);
    bindTenant($bot->tenant_id);

    expect(Message::query()->pluck('body')->all())->toBe(['do not lose me'])
        ->and(MessageDeadLetter::query()->sole()->status)->toBe(MessageDeadLetter::STATUS_REDRIVEN);
});

it('FS-05: a parked update that is not a message goes back through the first step as well', function (): void {
    $bot = repairBot();
    $job = new RouteTelegramUpdate($bot->id, ['update_id' => 778, 'business_connection' => repairGrant()]);
    $job->failed(new RuntimeException('database away'));
    bindTenant($bot->tenant_id);

    app(DeadLetters::class)->redrive(MessageDeadLetter::query()->sole()->identifier(), User::factory()->create());
    bindTenant($bot->tenant_id);

    expect(repairState())->toBe('pending');
});

it('FR-09: an OLDER connection update that is tried again later does not undo a newer one', function (): void {
    $bot = repairBot();
    repairConfirmed($bot);

    $older = (string) DB::selectOne('SELECT clock_timestamp() AS t')->t;
    $newer = (string) DB::selectOne('SELECT clock_timestamp() AS t')->t;

    // "Paused" arrived first and failed; "active again" arrived second and worked.
    RouteTelegramUpdate::dispatch($bot->id, ['update_id' => 2, 'business_connection' => repairGrant()], $newer);
    bindTenant($bot->tenant_id);
    RouteTelegramUpdate::dispatch($bot->id, ['update_id' => 1, 'business_connection' => repairGrant(canReply: false)], $older);
    bindTenant($bot->tenant_id);

    expect(repairState())->toBe('active');
});

/** The queue's own job, as the worker shows it to a try that is not the first. */
function repairAttempt(NormalizeInbound $job, int $attempt): NormalizeInbound
{
    return $job->setJob(new class($attempt) extends Illuminate\Queue\Jobs\FakeJob
    {
        public function __construct(private readonly int $attempt) {}

        public function attempts(): int
        {
            return $this->attempt;
        }

        public function uuid(): string
        {
            return '01a2c176-0000-7000-8000-00000000fa11';
        }
    });
}

/** A receipt photo whose first try saved the message and then lost Redis. */
function repairInterrupted(TelegramBot $bot): NormalizeInbound
{
    Queue::fake([ConfirmBatchTail::class, App\Jobs\Conversations\FetchInboundMedia::class]);
    $job = new NormalizeInbound('telegram', $bot->id, ['bot' => $bot->id, 'owner_phone' => false, 'update' => ['update_id' => 779, 'message' => repairMessage([
        'photo' => [['file_id' => 'fixture-receipt', 'file_unique_id' => 'u1', 'width' => 10, 'height' => 10, 'file_size' => 100]], 'caption' => 'my receipt',
    ], number: 61)]]);
    $cache = app(App\Domain\Conversations\Realtime\RealtimePusher::class);
    app()->bind(App\Domain\Conversations\Realtime\RealtimePusher::class, static fn () => throw new RuntimeException('redis away'));
    expect(static fn () => app()->call([repairAttempt($job, 1), 'handle']))->toThrow(RuntimeException::class, 'redis away');
    app()->bind(App\Domain\Conversations\Realtime\RealtimePusher::class, static fn () => $cache);
    Queue::assertNotPushed(App\Jobs\Conversations\FetchInboundMedia::class);

    return $job;
}

it('FS-05: a try that saved the message and then failed is FINISHED by the next one — the photo is fetched', function (): void {
    $bot = repairBot();
    $job = repairInterrupted($bot);

    app()->call([repairAttempt($job, 2), 'handle']);

    $message = Message::query()->sole();
    Queue::assertPushed(App\Jobs\Conversations\FetchInboundMedia::class, 1);
    Queue::assertPushed(ConfirmBatchTail::class, static fn (ConfirmBatchTail $tail): bool => $tail->messageId === $message->identifier());
    // One message, one event: nobody answers it twice.
    expect(DB::table('outbox')->where('name', 'message.received')->count())->toBe(1)
        ->and(DB::table('message_revisions')->count())->toBe(0);
});

it('FS-05: a job that went back without using a try finishes such a message as well — the photo is fetched (ADR 0054)', function (): void {
    $bot = repairBot();
    $job = repairInterrupted($bot);
    $queue = (new App\Support\Queue\PatientRedisConnector(app('redis')))->connect(['queue' => 'x'] + config('queue.connections.redis'));
    $body = json_encode(['uuid' => '01a2c176-0000-7000-8000-00000000fa11', 'attempts' => 0, 'given_back' => 1, 'cut' => 1], JSON_THROW_ON_ERROR);
    $again = new App\Support\Queue\ReturnableJob(app(), $queue, $body, $body, 'redis', 'x');
    expect($again->attempts())->toBe(1);

    app()->call([$job->setJob($again), 'handle']);

    Queue::assertPushed(App\Jobs\Conversations\FetchInboundMedia::class, 1);
    expect(DB::table('outbox')->where('name', 'message.received')->count())->toBe(1);
});

it('FS-05: "Re-drive" finishes such a message too', function (): void {
    $bot = repairBot();
    $job = repairInterrupted($bot);
    repairAttempt($job, 3)->failed(new RuntimeException('redis away'));
    bindTenant($bot->tenant_id);

    app(DeadLetters::class)->redrive(MessageDeadLetter::query()->sole()->identifier(), User::factory()->create());
    bindTenant($bot->tenant_id);

    Queue::assertPushed(App\Jobs\Conversations\FetchInboundMedia::class, 1);
});

it('EC-01: a finished old message does not become the end of the burst again, and a stored photo is not fetched twice', function (): void {
    $bot = repairBot();
    $job = repairInterrupted($bot);
    $old = Message::query()->sole();
    repairRoute($bot, ['message' => repairMessage(['text' => 'are you there?'], number: 62)]);
    DB::table('messages')->where('id', $old->identifier())->update(['media' => json_encode([['scan_status' => 'clean'] + $old->media[0]])]);

    app()->call([repairAttempt($job, 2), 'handle']);

    Queue::assertNotPushed(ConfirmBatchTail::class, static fn (ConfirmBatchTail $tail): bool => $tail->messageId === $old->identifier());
    Queue::assertNotPushed(App\Jobs\Conversations\FetchInboundMedia::class);
    $newest = Message::query()->where('body', 'are you there?')->sole();
    expect(app(App\Domain\Conversations\Inbound\BatchTailHint::class)->confirm($old->conversation_id, $newest->identifier()))->toBeTrue();
});

/** A customer message that never got past the first, or the second, step. */
function repairParked(TelegramBot $bot, string $step): MessageDeadLetter
{
    $update = ['update_id' => 780, 'business_message' => repairMessage(['text' => 'kept'], connection: 'conn-repair-1')];
    $job = $step === 'router' ? new RouteTelegramUpdate($bot->id, $update)
        : repairAttempt(new NormalizeInbound('telegram', $bot->id, ['bot' => $bot->id, 'owner_phone' => false, 'update' => $update]), 3);
    $job->failed(new RuntimeException('database away'));
    bindTenant($bot->tenant_id);

    return MessageDeadLetter::query()->sole();
}

it('FS-05: a parked message of an account that reconnected is re-driven on the account\'s connection of today', function (string $step): void {
    $bot = repairBot();
    repairConfirmed($bot);
    $letter = repairParked($bot, $step);
    app(ConnectionLifecycle::class)->applyUpdate($bot->id, repairGrant(enabled: false));
    repairConfirmed($bot, 'conn-repair-new');

    app(DeadLetters::class)->redrive($letter->identifier(), User::factory()->create());
    bindTenant($bot->tenant_id);

    expect(Message::query()->pluck('body')->all())->toBe(['kept'])
        ->and(DB::table('conversations')->value('business_connection_id'))->toBe('conn-repair-new', 'the reply must leave on the live line');
})->with(['router', 'normalizer']);

it('FS-05: a parked message whose account is not connected is refused with a clear text and stays on the page', function (string $step): void {
    $bot = repairBot();
    repairConfirmed($bot);
    $letter = repairParked($bot, $step);
    app(ConnectionLifecycle::class)->applyUpdate($bot->id, repairGrant(enabled: false));
    // Another account is not the same line.
    repairConfirmed($bot, 'conn-repair-2', 800901);

    $operator = grantPermissions(User::factory()->create(), ['tickets.reply'], 'Repair Operator');
    $answer = test()->actingAs($operator, 'staff')->postJson('https://localhost/api/staff/conversations/dead-letters/'.$letter->identifier().'/redrive');
    bindTenant($bot->tenant_id);

    $answer->assertStatus(409);
    expect($answer->json('code'))->toBe('dead_letter_line_closed')
        ->and($answer->json('detail'))->toBe((string) __('messaging.dead_letters.line_closed'))
        ->and($letter->refresh()->status)->toBe(MessageDeadLetter::STATUS_PARKED)
        ->and(Message::query()->count())->toBe(0);
})->with(['router', 'normalizer']);

it('a long poll keeps every answer, and a value that is cut says so', function (): void {
    $bot = repairBot();
    $answers = array_map(static fn (int $i): array => ['text' => $i.str_repeat('a', 90)], range(1, 10));
    repairRoute($bot, ['message' => repairMessage(['poll' => ['question' => 'Which game?', 'options' => $answers]])]);
    repairRoute($bot, ['message' => repairMessage(['venue' => ['title' => str_repeat('b', 400), 'address' => 'Bole']], number: 7002)]);

    [$poll, $venue] = Message::query()->orderBy('id')->pluck('body')->all();
    expect($poll)->toContain('10'.str_repeat('a', 90))
        ->and($venue)->toContain(str_repeat('b', 50))->toContain('…')->toContain('Bole');
});
