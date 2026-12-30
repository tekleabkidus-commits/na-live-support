<?php

declare(strict_types=1);

use App\Domain\Conversations\Adapters\InboundSender;
use App\Domain\Customers\Identity\IdentityResolution;
use App\Domain\Customers\Profile\CustomerNames;
use App\Domain\Tickets\Creation\CreateTicket;
use App\Domain\Tickets\Creation\NewTicket;
use App\Domain\Tickets\Creation\TicketSource;
use App\Jobs\Conversations\ConfirmBatchTail;
use App\Jobs\Conversations\FetchInboundMedia;
use App\Jobs\Conversations\NormalizeInbound;
use App\Jobs\Telegram\RouteTelegramUpdate;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\TelegramBot;
use App\Support\Tenancy\ResolutionSource;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| Doc 05 FR-11 with Doc 08 FR-07 / FR-10 — whose profile a Business chat belongs to
|--------------------------------------------------------------------------
| The customer of a Business chat is the person of that chat: the chat's own Telegram number. `from` says who wrote
| a message, and that is a separate fact.
*/

const BUSINESS_OWNER = 700700700;
const BUSINESS_PERSON = 900000501;

function businessChatBot(): TelegramBot
{
    Queue::fake([ConfirmBatchTail::class, FetchInboundMedia::class]);
    $tenant = createTenant();
    activateTenant($tenant);
    $bot = TelegramBot::query()->create(['telegram_bot_id' => 8144038606, 'username' => 'fixture_business_bot', 'display_name' => 'Fixture Business Bot', 'mode' => 'hybrid', 'status' => 'active']);
    DB::table('telegram_business_connections')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $bot->tenant_id, 'bot_id' => $bot->id, 'connection_id' => 'conn-business-1', 'account_user_id' => BUSINESS_OWNER, 'account_name' => 'Fixture Support', 'user_chat_id' => BUSINESS_OWNER, 'state' => 'active', 'can_reply' => true]);

    return $bot;
}

/** @return array<string, mixed> */
function businessUpdate(int $from, string $text, int $id, array $chat = [], array $who = [], string $kind = 'business_message'): array
{
    $who += $from === BUSINESS_OWNER ? ['first_name' => 'Fixture', 'last_name' => 'Owner', 'username' => 'fixture_owner'] : ['first_name' => 'Hanna', 'last_name' => 'Girma', 'username' => 'fixture_hanna'];

    return ['update_id' => $id, $kind => [
        'message_id' => $id, 'business_connection_id' => 'conn-business-1', 'date' => 1754700000, 'text' => $text,
        'from' => ['id' => $from, 'is_bot' => false] + $who,
        'chat' => $chat + ['id' => BUSINESS_PERSON, 'type' => 'private'],
    ] + ($kind === 'edited_business_message' ? ['edit_date' => 1754700005] : [])];
}

function businessRoute(TelegramBot $bot, array $update): void
{
    RouteTelegramUpdate::dispatch($bot->id, $update);
    bindTenant($bot->tenant_id);
}

/** The one profile there is, and that it is the person's. */
function thePersonOfTheChat(): string
{
    $identities = DB::table('customer_identities')->get(['customer_id', 'type', 'value', 'metadata']);
    expect($identities->pluck('value')->all())->toBe([(string) BUSINESS_PERSON], 'not the person of the chat')
        ->and(DB::table('customers')->count())->toBe(1)
        ->and($identities[0]->metadata)->not->toContain('Owner')->not->toContain('fixture_owner');

    return $identities[0]->customer_id;
}

it('the customer of a Business chat is the person of that chat, for its messages, events and tickets', function (string $kind): void {
    $bot = businessChatBot();
    businessRoute($bot, businessUpdate(BUSINESS_OWNER, 'hello from the phone', 960001, ['first_name' => 'Hanna', 'username' => 'fixture_hanna'], kind: $kind));

    $person = thePersonOfTheChat();
    $chat = Conversation::query()->sole();
    expect($chat->customer_id)->toBe($person)
        ->and(app(CustomerNames::class)->of($person))->toBe('Hanna')
        ->and(Message::query()->sole()->author_type)->toBe('agent')
        ->and(json_decode((string) DB::table('outbox')->where('name', 'conversation.created')->sole()->payload, true)['customer_id'])->toBe($person)
        ->and(json_decode((string) DB::table('outbox')->where('name', 'message.received')->sole()->payload, true)['customer_id'])->toBe($person);

    businessRoute($bot, businessUpdate(BUSINESS_PERSON, 'thank you', 960002));
    expect(thePersonOfTheChat())->toBe($person)
        ->and(Conversation::query()->sole()->customer_id)->toBe($person)
        ->and(app(CustomerNames::class)->of($person))->toBe('Hanna Girma')
        ->and(Message::query()->where('author_type', 'customer')->sole()->author_id)->toBe($person)
        ->and(app(CreateTicket::class)->create(new NewTicket($chat->refresh(), TicketSource::Agent))->customer_id)->toBe($person);
})->with(['a new message' => 'business_message', 'an edit' => 'edited_business_message']);

it('a photo album: one chat, one profile, the person\'s', function (): void {
    $bot = businessChatBot();
    foreach ([960003, 960004, 960005] as $id) {
        $update = businessUpdate(BUSINESS_OWNER, '', $id, ['first_name' => 'Hanna']);
        unset($update['business_message']['text']);
        $update['business_message'] += ['media_group_id' => 'album-1', 'photo' => [['file_id' => 'fixture-'.$id, 'file_unique_id' => 'u'.$id, 'width' => 90, 'height' => 90, 'file_size' => 900]]];
        businessRoute($bot, $update);
    }

    expect(Conversation::query()->sole()->customer_id)->toBe(thePersonOfTheChat())->and(Message::query()->where('author_type', 'agent')->where('kind', 'photo')->count())->toBe(3);
});

it('a deletion in a chat that is not known makes nothing', function (): void {
    $bot = businessChatBot();
    businessRoute($bot, ['update_id' => 960006, 'deleted_business_messages' => ['business_connection_id' => 'conn-business-1', 'chat' => ['id' => BUSINESS_PERSON, 'type' => 'private', 'first_name' => 'Hanna'], 'message_ids' => [1, 2]]]);

    expect(DB::table('customers')->count())->toBe(0)->and(Conversation::query()->count())->toBe(0);
});

it('the chat of the support account with itself stays the support account\'s', function (): void {
    $bot = businessChatBot();
    businessRoute($bot, businessUpdate(BUSINESS_OWNER, 'a note to myself', 960007, ['id' => BUSINESS_OWNER, 'first_name' => 'Fixture']));

    expect(DB::table('customer_identities')->sole()->value)->toBe((string) BUSINESS_OWNER)
        ->and(Conversation::query()->sole()->customer_id)->toBe(DB::table('customer_identities')->sole()->customer_id);
});

it('the support account\'s own chat and the chat with a person have two profiles', function (): void {
    $bot = businessChatBot();
    businessRoute($bot, businessUpdate(BUSINESS_OWNER, 'a note to myself', 960008, ['id' => BUSINESS_OWNER]));
    $own = DB::table('customer_identities')->sole()->customer_id;
    businessRoute($bot, businessUpdate(BUSINESS_OWNER, 'hello from the phone', 960009));

    $chat = Conversation::query()->where('external_chat_id', (string) BUSINESS_PERSON)->sole();
    expect($chat->customer_id)->not->toBe($own)
        ->toBe(DB::table('customer_identities')->where('value', (string) BUSINESS_PERSON)->sole()->customer_id);
});

it('the order in which two messages arrive makes no difference: one profile, the person\'s', function (): void {
    $bot = businessChatBot();
    businessRoute($bot, businessUpdate(BUSINESS_OWNER, 'an answer', 960012, ['first_name' => 'Hanna']));
    businessRoute($bot, businessUpdate(BUSINESS_PERSON, 'a question', 960011));

    expect(Conversation::query()->sole()->customer_id)->toBe(thePersonOfTheChat())->and(Message::query()->count())->toBe(2);
});

it('a profile without a name is completed by the person\'s own message', function (): void {
    $bot = businessChatBot();
    businessRoute($bot, businessUpdate(BUSINESS_OWNER, 'hello', 960021));
    expect(app(CustomerNames::class)->of(thePersonOfTheChat()))->toBeNull();

    businessRoute($bot, businessUpdate(BUSINESS_PERSON, 'hello you', 960022));
    expect(app(CustomerNames::class)->of(thePersonOfTheChat()))->toBe('Hanna Girma')
        ->and(DB::table('customer_identities')->value('metadata'))->toContain('fixture_hanna')->not->toContain('history')
        ->and(json_decode((string) DB::table('outbox')->where('name', 'customer.updated')->sole()->payload, true)['customer_id'])->toBe(thePersonOfTheChat(), 'the customer search is not told the name');

    businessRoute($bot, businessUpdate(BUSINESS_PERSON, 'hello again', 960023));
    businessRoute($bot, businessUpdate(BUSINESS_OWNER, 'hello to you', 960024, ['first_name' => 'Old Name']));
    expect(DB::table('outbox')->where('name', 'customer.updated')->count())->toBe(1, 'an event although no name changed');
});

it('what another person\'s message says about a customer fills an empty name and replaces none', function (): void {
    $bot = businessChatBot();
    businessRoute($bot, businessUpdate(BUSINESS_OWNER, 'one', 960031));
    businessRoute($bot, businessUpdate(BUSINESS_OWNER, 'two', 960032, ['first_name' => 'Hanna', 'username' => 'fixture_old']));
    expect(app(CustomerNames::class)->of(thePersonOfTheChat()))->toBe('Hanna');

    businessRoute($bot, businessUpdate(BUSINESS_PERSON, 'three', 960033));
    $said = DB::table('customer_identities')->value('metadata');
    businessRoute($bot, businessUpdate(BUSINESS_OWNER, 'four', 960034, ['first_name' => 'Old Name', 'username' => 'fixture_old']));
    businessRoute($bot, businessUpdate(BUSINESS_OWNER, 'five', 960035));

    expect(DB::table('customer_identities')->value('metadata'))->toBe($said)->and(app(CustomerNames::class)->of(thePersonOfTheChat()))->toBe('Hanna Girma');
});

it('a person who is known from the chat with the bot has the same profile in the Business chat', function (): void {
    $bot = businessChatBot();
    $direct = businessUpdate(BUSINESS_PERSON, 'to the bot', 960041, kind: 'message');
    unset($direct['message']['business_connection_id']);
    businessRoute($bot, $direct);
    $person = thePersonOfTheChat();
    businessRoute($bot, businessUpdate(BUSINESS_OWNER, 'from the phone', 960042));

    expect(thePersonOfTheChat())->toBe($person)->and(Conversation::query()->pluck('customer_id')->unique()->all())->toBe([$person]);
});

it('several messages at the same moment make one chat and one profile', function (): void {
    $bot = businessChatBot();
    $tenantId = (string) $bot->tenant_id;
    // The staff identity of the phone is there already: it is not what is asked here.
    businessRoute($bot, businessUpdate(BUSINESS_OWNER, 'earlier, to somebody else', 960050, ['id' => 900000502]));
    commitFixtures();
    foreach (['pgsql', 'pgsql_migrator', 'pgsql_platform'] as $connection) {
        DB::purge($connection);
    }
    $dir = sys_get_temp_dir().'/business-race-'.bin2hex(random_bytes(4));
    mkdir($dir);
    $pids = [];
    try {
        foreach ([BUSINESS_OWNER, BUSINESS_PERSON, BUSINESS_OWNER, BUSINESS_PERSON] as $n => $from) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                try {
                    DB::connection('pgsql')->statement("SELECT set_config('app.tenant_id', ?, false)", [$tenantId]);
                    app(TenantContext::class)->clear();
                    app(TenantContext::class)->bind($tenantId, ResolutionSource::Console);
                    foreach (array_keys(app('redis')->connections()) as $shared) {
                        app('redis')->purge($shared); // the parent's line: two processes would read each other's answers
                    }
                    $update = businessUpdate($from, 'at once '.$n, 960052 + $n);
                    app()->call([new NormalizeInbound('telegram', $bot->id, ['bot' => $bot->id, 'update' => $update, 'owner_phone' => $from === BUSINESS_OWNER]), 'handle']);
                    file_put_contents("{$dir}/{$n}", 'done');
                } catch (Throwable $e) {
                    file_put_contents("{$dir}/{$n}", $e::class.': '.$e->getMessage());
                }
                posix_kill(posix_getpid(), SIGKILL);
            }
            $pids[] = $pid;
        }
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
        }
        DB::purge('pgsql');
        bindTenant($tenantId, ResolutionSource::Console);

        expect(array_map(static fn (int $n): string => (string) file_get_contents("{$dir}/{$n}"), range(0, 3)))->toBe(array_fill(0, 4, 'done'))
            ->and(Conversation::query()->where('external_chat_id', (string) BUSINESS_PERSON)->sole()->customer_id)
            ->toBe(DB::table('customer_identities')->where('value', (string) BUSINESS_PERSON)->sole()->customer_id)
            ->and(DB::table('customers')->count())->toBe(2, 'one for each person')
            ->and(Message::query()->count())->toBe(5);
    } finally {
        array_map('unlink', glob("{$dir}/*") ?: []);
        @rmdir($dir);
        DB::purge('pgsql');
        cleanupTenants([$tenantId]);
    }
});

it('outside a Business chat the writer is the customer, also where the chat has another number', function (): void {
    $bot = businessChatBot();
    $direct = businessUpdate(BUSINESS_PERSON, 'to the bot, by itself', 960061, ['id' => 900000777, 'type' => 'private'], kind: 'message');
    unset($direct['message']['business_connection_id']);
    businessRoute($bot, $direct);

    expect(Conversation::query()->sole()->customer_id)->toBe(thePersonOfTheChat());
});

it('the customer search is told when the person\'s own message brings a better name', function (array $chat): void {
    $bot = businessChatBot();
    businessRoute($bot, businessUpdate(BUSINESS_OWNER, 'hello', 960071, $chat));
    expect(app(CustomerNames::class)->of(thePersonOfTheChat()))->not->toBeNull()
        ->and(DB::table('outbox')->where('name', 'customer.updated')->count())->toBe(0);
    businessRoute($bot, businessUpdate(BUSINESS_PERSON, 'hello you', 960072));

    expect(app(CustomerNames::class)->of(thePersonOfTheChat()))->toBe('Hanna Girma')
        ->and(DB::table('outbox')->where('name', 'customer.updated')->count())->toBe(1);
})->with(['only a username' => [['username' => 'fixture_hanna']], 'only a first name' => [['first_name' => 'Hanna']]]);

/** What the person said and what somebody else's update says about them, as the resolver gets it. */
function saidBy(string $who): InboundSender
{
    return $who === 'the person'
        ? new InboundSender((string) BUSINESS_PERSON, 'Hanna Girma', 'fixture_hanna')
        : new InboundSender((string) BUSINESS_PERSON, 'Old Name', null, selfReported: false);
}

/** Runs $work once, from another session, in the moment before the first statement that contains $sql. */
function justBefore(string $sql, Closure $work): void
{
    $done = false;
    DB::connection()->beforeExecuting(function (string $statement) use ($sql, $work, &$done): void {
        if (! $done && str_contains($statement, $sql)) {
            $done = true;
            $work(DB::connection('pgsql_platform'));
        }
    });
}

it('both messages at once: the person\'s own name stays, whoever makes the profile', function (string $first, string $second): void {
    $bot = businessChatBot();
    $tenantId = (string) $bot->tenant_id;
    legacyIdentityShapeEnforce();
    commitFixtures();
    try {
        // The other message makes the profile after this one has looked and found none.
        justBefore('INSERT INTO customer_identities', function (Connection $other) use ($tenantId, $first): void {
            $said = saidBy($first);
            $other->table('customers')->insert(['id' => $id = (string) Str::uuid7(), 'tenant_id' => $tenantId, 'is_shell' => true, 'created_source' => 'telegram']);
            $other->table('customer_identities')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'customer_id' => $id, 'channel' => 'telegram', 'external_user_id' => $said->externalUserId,
                'type' => 'telegram', 'value' => $said->externalUserId, 'source' => 'channel_auto', 'metadata' => json_encode(array_filter(['display' => $said->display, 'username' => $said->username]))]);
        });
        app(IdentityResolution::class)->resolveInbound('telegram', saidBy($second));

        expect(json_decode((string) DB::table('customer_identities')->sole()->metadata, true))->toMatchArray(['display' => 'Hanna Girma', 'username' => 'fixture_hanna']);
    } finally {
        cleanupTenants([$tenantId]);
    }
})->with([['somebody else', 'the person'], ['the person', 'somebody else']]);

it('a name that was saved since the profile was read is not written over', function (): void {
    $bot = businessChatBot();
    $tenantId = (string) $bot->tenant_id;
    app(IdentityResolution::class)->resolveInbound('telegram', new InboundSender((string) BUSINESS_PERSON, 'telegram:'.BUSINESS_PERSON, null, selfReported: false));
    commitFixtures();
    try {
        $read = false;
        DB::listen(function (QueryExecuted $query) use (&$read, $tenantId): void {
            if ($read || $query->connectionName !== 'pgsql' || ! str_contains($query->sql, 'from "customer_identities"')) {
                return;
            }
            $read = true;
            DB::connection('pgsql_platform')->table('customer_identities')->where('tenant_id', $tenantId)->update(['metadata' => '{"display":"Hanna Girma","username":"fixture_hanna"}']);
        });
        app(IdentityResolution::class)->resolveInbound('telegram', saidBy('somebody else'));

        expect($read)->toBeTrue()
            ->and(json_decode((string) DB::table('customer_identities')->sole()->metadata, true))->toBe(['display' => 'Hanna Girma', 'username' => 'fixture_hanna']);
    } finally {
        cleanupTenants([$tenantId]);
    }
});

it('a blocked customer who writes to another bot of the company is blocked there too, until the block ends', function (): void {
    $bot = businessChatBot();
    businessRoute($bot, businessUpdate(BUSINESS_PERSON, 'fixture question', 1));
    $customer = (string) DB::table('customers')->value('id');
    $by = App\Models\User::factory()->create()->identifier();
    app(App\Domain\Customers\Blocking\BlockCustomer::class)->block($customer, 'fixture', $by);
    $second = TelegramBot::query()->create(['telegram_bot_id' => 8144038608, 'username' => 'fixture_second_bot', 'display_name' => 'Fixture Second Bot', 'mode' => 'direct', 'status' => 'active']);

    businessRoute($second, ['update_id' => 9, 'message' => ['message_id' => 9, 'date' => 1754700000, 'text' => 'fixture again', 'from' => ['id' => BUSINESS_PERSON, 'is_bot' => false, 'first_name' => 'Hanna'], 'chat' => ['id' => BUSINESS_PERSON, 'type' => 'private']]]);

    $chat = DB::table('conversations')->where('channel_ref_id', $second->id)->sole();
    expect($chat->customer_id)->toBe($customer)->and($chat->state)->toBe('blocked')
        ->and(DB::table('messages')->where('conversation_id', $chat->id)->value('quarantined'))->toBeTrue()
        ->and(DB::table('customer_block_cascade_items')->where('conversation_id', $chat->id)->whereNull('restored_at')->count())->toBe(1);

    app(App\Domain\Customers\Blocking\BlockCustomer::class)->unblock($customer, 'fixture', $by);
    $event = DB::table('outbox')->where('name', 'customer.unblocked')->first();
    DB::table('events')->insertOrIgnore(['id' => $event->event_id, 'tenant_id' => $bot->tenant_id, 'name' => $event->name, 'schema_version' => 1, 'payload' => $event->payload]);
    (new App\Jobs\Customers\BlockingCascadeConsumer($event->event_id))->handle(app(App\Domain\Conversations\Actions\ConversationBlocking::class));
    expect(DB::table('conversations')->where('id', $chat->id)->value('state'))->toBe('active');
});
