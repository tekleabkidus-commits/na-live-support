<?php

declare(strict_types=1);

use App\Jobs\Conversations\ConfirmBatchTail;
use App\Jobs\Conversations\NormalizeInbound;
use App\Models\Message;
use App\Models\TelegramBot;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/*
|--------------------------------------------------------------------------
| An edit that comes at the same moment as its message (Doc 04 FR-21, BR-03)
|--------------------------------------------------------------------------
|
| Several workers take in messages. A person who corrects a word at once sends
| two updates with one message number, and either of them may be saved first.
*/

function quickEditBot(): TelegramBot
{
    Queue::fake([ConfirmBatchTail::class]);
    $tenant = createTenant();
    activateTenant($tenant);
    bindTenant($tenant);
    $bot = TelegramBot::query()->create(['telegram_bot_id' => 8144038607, 'username' => 'fixture_quick_bot', 'display_name' => 'Fixture Quick Bot', 'mode' => 'hybrid', 'status' => 'active']);
    DB::table('telegram_business_connections')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $bot->tenant_id, 'bot_id' => $bot->id, 'connection_id' => 'conn-quick-1', 'account_user_id' => 900000799, 'account_name' => 'Fixture Support', 'user_chat_id' => 900000799, 'state' => 'active', 'can_reply' => true]);

    return $bot;
}

/**
 * The original (edited: false) or its correction, as the inbound step gets it.
 *
 * @return array<string, mixed>
 */
function quickEditRaw(TelegramBot $bot, bool $edited, bool $business = true, int $number = 7001): array
{
    $message = ($business ? ['business_connection_id' => 'conn-quick-1'] : []) + [
        'message_id' => $number,
        'from' => ['id' => 900000701, 'is_bot' => false, 'first_name' => 'Fixture'],
        'chat' => ['id' => 900000701, 'type' => 'private', 'first_name' => 'Fixture'],
        'date' => 1754700000,
        'text' => $edited ? 'my deposit is missing' : 'my deposit is mising',
    ] + ($edited ? ['edit_date' => 1754700001] : []);

    return ['bot' => $bot->id, 'update' => ['update_id' => random_int(1, 999_999_999), ($edited ? 'edited_' : '').($business ? 'business_message' : 'message') => $message]];
}

/** @param array<string, mixed> $raw */
function quickEditTakeIn(TelegramBot $bot, array $raw): void
{
    app()->call([new NormalizeInbound('telegram', $bot->id, $raw), 'handle']);
}

/**
 * @param  array<string, mixed>  $raw
 * @param  array<string, string>  $stand
 */
function quickEditElsewhere(TelegramBot $bot, array $raw, array $stand = []): Process
{
    $process = new Process([PHP_BINARY, 'tests/Support/act-on-a-customer.php', 'update', (string) $bot->tenant_id,
        json_encode(['bot' => $bot->id, 'raw' => $raw] + $stand, JSON_THROW_ON_ERROR)], base_path(), timeout: 60);
    $process->start();

    return $process;
}

/** @return array<string, mixed> */
function quickEditSaid(Process $process): array
{
    $process->wait();
    $lines = explode("\n", trim($process->getOutput()));

    return (array) json_decode((string) end($lines), true) + ($process->isSuccessful() ? [] : ['error' => $process->getErrorOutput()]);
}

function expectOneCorrectedMessage(int $messages = 1): void
{
    $message = Message::query()->where('external_message_id', '7001')->get();
    expect($message->pluck('body')->all())->toBe(['my deposit is missing'])
        ->and($message->sole()->edited_at)->not->toBeNull()
        ->and(DB::table('message_revisions')->pluck('prior_body')->all())->toBe(['my deposit is mising'])
        ->and(DB::table('outbox')->where('name', 'message.received')->count())->toBe($messages)
        ->and(DB::table('outbox')->where('name', 'message.edited')->count())->toBe(1)
        ->and(DB::table('conversations')->count())->toBe(1);
}

dataset('who is saved first', ['the message' => [false], 'the edit' => [true]]);
dataset('the way in', ['Business chat' => [true], 'chat with the bot' => [false]]);

it('one is saved while the other has already looked for it: one message with the last text', function (bool $editFirst, bool $business): void {
    $bot = quickEditBot();
    quickEditTakeIn($bot, quickEditRaw($bot, false, $business, 7000)); // the chat is known
    commitFixtures();
    try {
        $other = null;
        DB::connection()->beforeExecuting(function (string $sql) use ($bot, $editFirst, $business, &$other): void {
            if ($other === null && str_contains($sql, '"last_customer_message_at"') && str_starts_with($sql, 'update')) {
                $other = quickEditSaid(quickEditElsewhere($bot, quickEditRaw($bot, $editFirst, $business)));
            }
        });
        quickEditTakeIn($bot, quickEditRaw($bot, ! $editFirst, $business));

        expect($other)->toHaveKey('id');
        expectOneCorrectedMessage(2);
    } finally {
        cleanupTenants([(string) $bot->tenant_id]);
    }
})->with('who is saved first')->with('the way in');

it('one is just being saved when the other comes: it waits and is the same message', function (bool $editFirst, bool $known): void {
    $bot = quickEditBot();
    if ($known) {
        quickEditTakeIn($bot, quickEditRaw($bot, false, number: 7000));
    }
    commitFixtures();
    $other = quickEditElsewhere($bot, quickEditRaw($bot, $editFirst), ['stand_after_sql' => 'insert into "messages"', 'until' => 'somebody waits']);
    try {
        $other->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'standing'));
        quickEditTakeIn($bot, quickEditRaw($bot, ! $editFirst));

        expect(quickEditSaid($other))->toHaveKey('id')->toHaveKey('waited', true);
        expectOneCorrectedMessage($known ? 2 : 1);
    } finally {
        $other->stop(0);
        cleanupTenants([(string) $bot->tenant_id]);
    }
})->with('who is saved first')->with(['a known chat' => [true], 'the first message of the chat' => [false]]);

it('the same number on another line of the chat is still a message of its own', function (): void {
    $bot = quickEditBot();
    quickEditTakeIn($bot, quickEditRaw($bot, false));
    quickEditTakeIn($bot, quickEditRaw($bot, false, business: false));

    expect(Message::query()->where('external_message_id', '7001')->count())->toBe(2);
});

it('an offline form that is sent again after its ticket is closed is a message again', function (): void {
    $bot = quickEditBot();
    $adapter = app(App\Domain\Conversations\Adapters\AdapterRegistry::class)->adapter('telegram');
    $inbound = $adapter->handleWebhook(quickEditRaw($bot, false));
    $customer = app(App\Domain\Customers\Identity\IdentityResolution::class)->resolveInbound('telegram', $inbound->customer())->customerId;
    $persister = app(App\Domain\Conversations\Inbound\InboundPersister::class);
    $persister->persist('telegram', $bot->id, $inbound, $customer);

    expect($persister->persist('telegram', $bot->id, $inbound, $customer)->wasRecentlyCreated)->toBeTrue(); // the form asks for itself
});
