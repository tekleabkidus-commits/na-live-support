<?php

declare(strict_types=1);

use App\Domain\Conversations\Adapters\InboundSender;
use App\Domain\Customers\Identity\IdentityResolution;
use App\Domain\Customers\Identity\UnlinkIdentity;
use App\Domain\Customers\Merge\CustomerMerge;
use App\Domain\Customers\Merge\MergeRunning;
use App\Domain\Customers\Profile\CustomerNames;
use App\Domain\Customers\Repair\ChatCustomerRepair;
use App\Domain\Customers\Rollups\CustomerRollups;
use App\Models\Conversation;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/*
|--------------------------------------------------------------------------
| telegram:repair-chat-customers (Doc 05 FR-11, Doc 08 FR-10)
|--------------------------------------------------------------------------
| Checks and puts right the customer of Business chats: the profile of the chat's own Telegram number, for the chat and
| its tickets.
*/

const REPAIR_ACCOUNT = '700700700';

beforeEach(function (): void {
    legacyIdentityShapeEnforce();
    [$this->tenants, $this->processes] = [[], []];
});

afterEach(function (): void {
    foreach ($this->processes as $process) {
        $process->stop(0); // one that still stands in its transaction would hold the rows
    }
    DB::purge('pgsql_second');
    cleanupTenants($this->tenants);
});

/** @return object{tenant: string, account: string} a company with one more profile */
function accountWithAProfile(): object
{
    $tenant = createTenant();
    activateTenant($tenant);
    $tenantId = $tenant->identifier();
    test()->tenants = [...test()->tenants, $tenantId]; // the command commits, so nothing rolls it back
    $bot = App\Models\TelegramBot::query()->create(['telegram_bot_id' => random_int(1_000_000_000, 9_999_999_999), 'username' => 'fixture_repair_bot', 'display_name' => 'Fixture Repair Bot', 'mode' => 'business', 'status' => 'active']);
    DB::table('telegram_business_connections')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'bot_id' => $bot->id, 'connection_id' => 'conn-repair', 'account_user_id' => (int) REPAIR_ACCOUNT, 'account_name' => 'Fixture Support', 'user_chat_id' => (int) REPAIR_ACCOUNT, 'state' => 'revoked']);

    return (object) ['tenant' => $tenantId, 'account' => telegramPerson(REPAIR_ACCOUNT, 'Fixture Support')];
}

function telegramPerson(string $number, string $name): string
{
    return app(IdentityResolution::class)->resolveInbound('telegram', new InboundSender($number, $name, null))->customerId;
}

/** A chat with this number on this profile, with one ended and one open ticket. */
function standsOn(object $s, string $customerId, string $number): Conversation
{
    $chat = Conversation::query()->findOrFail(anchoredConversation($s->tenant, $customerId, $number));
    inboxTicketRow($s->tenant, $chat, 'closed');
    inboxTicketRow($s->tenant, $chat, 'open');
    app(CustomerRollups::class)->recompute($customerId);

    return $chat;
}

/** @return array{code: int, says: string} */
function repairChats(object $s, bool $dryRun = false): array
{
    $code = runScheduledCommand('telegram:repair-chat-customers', $dryRun ? ['--dry-run' => true] : []);
    bindTenant($s->tenant);

    return ['code' => $code, 'says' => Artisan::output()];
}

/** Everything a repair could change. */
function whoOwnsWhat(): array
{
    return [
        DB::table('conversations')->orderBy('id')->pluck('customer_id', 'id')->all(),
        DB::table('tickets')->orderBy('id')->pluck('customer_id', 'id')->all(),
        DB::table('customers')->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all(),
        DB::table('customer_identities')->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all(),
        DB::table('outbox')->count(), DB::table('audit_log')->count(),
    ];
}

/** The inbox rows and the event that brings them up to date. */
function inboxReads(): void
{
    foreach (DB::table('tickets')->orderBy('id')->pluck('id')->all() as $ticket) {
        app(App\Domain\Inbox\ReadModels\ListProjector::class)->recomputeTicket($ticket);
    }
}

function relayRenames(object $s): void
{
    foreach (DB::table('outbox')->where('name', 'customer.updated')->orderBy('id')->get() as $row) {
        runListProjector(inboxSeedEvent('customer.updated', (array) json_decode($row->payload, true)));
        bindTenant($s->tenant);
    }
}

it('--dry-run says what would be done and changes nothing', function (): void {
    $s = accountWithAProfile();
    $first = standsOn($s, $s->account, '900000601');
    $second = standsOn($s, $s->account, '900000602');
    $known = telegramPerson('900000602', 'Fixture Hanna');
    $before = whoOwnsWhat();

    ['code' => $code, 'says' => $says] = repairChats($s, dryRun: true);

    expect($code)->toBe(0)->and(whoOwnsWhat())->toBe($before)
        ->and($says)->toContain("company {$s->tenant}: 2 chat(s) to look at, on 1 profile(s), of which 0 keep what staff entered")
        ->toContain("chat {$first->identifier()}: would go with 2 ticket(s) to a new profile")
        ->toContain("chat {$second->identifier()}: would go with 2 ticket(s) to profile {$known}")
        ->toContain('dry run: 2 chat(s) would go to the person of the chat, 0 for a person to look at, 0 to try again')
        ->not->toContain('Hanna')->not->toContain('Support')->not->toContain('900000');
});

it('the chat, all its tickets, the counters and the inbox row are the person\'s; the first profile stays', function (bool $known): void {
    $s = accountWithAProfile();
    $chat = standsOn($s, $s->account, '900000601');
    $person = $known ? telegramPerson('900000601', 'Fixture Hanna') : null;
    inboxReads();

    $run = repairChats($s);
    expect($run['code'])->toBe(0, $run['says']);

    $owner = (string) $chat->refresh()->customer_id;
    $known ? expect($owner)->toBe($person) : expect($owner)->not->toBe($s->account);
    expect(DB::table('customer_identities')->where('value', '900000601')->sole()->customer_id)->toBe($owner)
        ->and(app(CustomerNames::class)->of($owner))->toBe($known ? 'Fixture Hanna' : null)
        ->and(Ticket::query()->pluck('customer_id')->unique()->all())->toBe([$owner])
        ->and((array) DB::table('customers')->where('id', $owner)->first(['tickets_count', 'open_tickets']))->toBe(['tickets_count' => 2, 'open_tickets' => 1])
        ->and((array) DB::table('customers')->where('id', $s->account)->first(['tickets_count', 'open_tickets', 'merged_into_id']))->toBe(['tickets_count' => 0, 'open_tickets' => 0, 'merged_into_id' => null])
        ->and(DB::table('customers')->count())->toBe(2);

    $audit = DB::table('audit_log')->where('action_key', 'conversation.customer_corrected')->sole();
    expect($audit->entity_id)->toBe($chat->identifier())->and($audit->actor_type)->toBe('system')
        ->and(json_decode((string) $audit->payload, true))->toMatchArray(['from_customer_id' => $s->account, 'to_customer_id' => $owner, 'moved_tickets' => 2]);

    relayRenames($s);
    expect(DB::table('ticket_list_items')->pluck('customer_id')->unique()->all())->toBe([$owner])
        ->and(DB::table('ticket_list_items')->pluck('customer_display_name')->unique()->all())->toBe([$known ? 'Fixture Hanna' : null]);

    // Twice is the same as once; and the person's next message finds this profile and names it.
    $after = whoOwnsWhat();
    expect(repairChats($s)['says'])->toContain('0 chat(s) went to the person of the chat')->and(whoOwnsWhat())->toBe($after)
        ->and(telegramPerson('900000601', 'Fixture Hanna Girma'))->toBe($owner)
        ->and(app(CustomerNames::class)->of($owner))->toBe('Fixture Hanna Girma');
})->with(['a new profile' => false, 'the profile that is there' => true]);

it('two chats of one person go to one profile, and the inbox marks them as two chats of one person', function (): void {
    $s = accountWithAProfile();
    $one = standsOn($s, $s->account, '900000604');
    $two = Conversation::query()->findOrFail(anchoredConversation($s->tenant, $s->account, '900000604', 'another_bot'));
    inboxTicketRow($s->tenant, $two, 'open');
    inboxReads();

    repairChats($s);
    relayRenames($s);

    expect($one->refresh()->customer_id)->toBe($two->refresh()->customer_id)->not->toBe($s->account)
        ->and(DB::table('ticket_list_items')->where('status', 'open')->pluck('dual_channel')->all())->toBe([true, true]);
});

it('a chat that stays loses its "two chats" mark, in whichever order the inbox reads the rows', function (string $last): void {
    $s = accountWithAProfile();
    $chats = ['stays' => standsOn($s, $s->account, '900000603'), 'goes' => standsOn($s, $s->account, '900000601')];
    $chats['stays']->forceFill(['state' => 'blocked'])->save();
    inboxReads();
    expect(DB::table('ticket_list_items')->where('status', 'open')->pluck('dual_channel')->all())->toBe([true, true]);
    DB::table('ticket_list_items')->where('conversation_id', $chats[$last]->identifier())->update(['updated_at' => now()]); // read last

    repairChats($s);
    relayRenames($s);

    expect(DB::table('ticket_list_items')->where('status', 'open')->pluck('dual_channel')->all())->toBe([false, false]);
})->with(['stays', 'goes']);

it('a chat is left for a person, and the output does not say why', function (Closure $mark): void {
    $s = accountWithAProfile();
    $chat = standsOn($s, $s->account, '900000601');
    $person = telegramPerson('900000601', 'Fixture Hanna');
    $mark($s, $chat, $person);
    $before = whoOwnsWhat();

    foreach ([true, false] as $dryRun) {
        ['code' => $code, 'says' => $says] = repairChats($s, $dryRun);
        expect($code)->toBe(0)->and($says)->toContain("  chat {$chat->identifier()}: stays, a person has to look at it\n")->toContain(', 1 for a person to look at')
            ->not->toMatch('/flag|gambl|block|opt|suppress|merge|sms/i');
        expect(whoOwnsWhat())->toBe($before);
    }
})->with([
    'gambling-help mark on the first profile' => fn (object $s) => DB::table('customers')->where('id', $s->account)->update(['rg_flag' => true]),
    'gambling-help mark on the person' => fn (object $s, Conversation $chat, string $person) => DB::table('customers')->where('id', $person)->update(['rg_flag' => true]),
    'the first profile is blocked' => fn (object $s) => DB::table('customers')->where('id', $s->account)->update(['blocked' => true]),
    'the person is blocked' => fn (object $s, Conversation $chat, string $person) => DB::table('customers')->where('id', $person)->update(['blocked' => true]),
    'the person\'s profile was merged away' => fn (object $s, Conversation $chat, string $person) => DB::table('customers')->where('id', $person)->update(['merged_into_id' => $s->account]),
    'the chat is blocked' => fn (object $s, Conversation $chat) => DB::table('conversations')->where('id', $chat->identifier())->update(['state' => 'blocked']),
    'no marketing for the first profile' => fn (object $s) => noMarketingFor($s, $s->account),
    'no marketing for the person' => fn (object $s, Conversation $chat, string $person) => noMarketingFor($s, $person),
    'the phone on the first profile opted out' => fn (object $s) => optedOut($s, $s->account),
    'the person\'s phone opted out' => fn (object $s, Conversation $chat, string $person) => optedOut($s, $person),
    'its ticket is one with a ticket of another chat' => function (object $s, Conversation $chat): void {
        $other = Conversation::query()->findOrFail(anchoredConversation($s->tenant, telegramPerson('900000609', 'Fixture Other'), '900000609'));
        [$target] = inboxTicketRow($s->tenant, $other, 'open');
        DB::table('tickets')->where('conversation_id', $chat->identifier())->where('status', 'closed')->update(['merged_into' => $target->identifier()]);
    },
    'a ticket of another chat is one with its ticket' => function (object $s, Conversation $chat): void {
        $other = Conversation::query()->findOrFail(anchoredConversation($s->tenant, telegramPerson('900000609', 'Fixture Other'), '900000609'));
        inboxTicketRow($s->tenant, $other, 'closed', ['merged_into' => DB::table('tickets')->where('conversation_id', $chat->identifier())->where('status', 'open')->value('id')]);
    },
    'an SMS still waits' => fn (object $s, Conversation $chat) => DB::table('sms_messages')->insert([
        'id' => (string) Str::uuid7(), 'tenant_id' => $s->tenant, 'customer_id' => $s->account, 'conversation_id' => $chat->identifier(),
        'event' => 'ticket_updated', 'language' => 'en', 'phone' => '+251900000601', 'state' => 'held', 'lane' => 'sms-transactional',
    ]),
]);

function noMarketingFor(object $s, string $customerId): void
{
    DB::table('customer_marketing_suppressions')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $s->tenant, 'customer_id' => $customerId, 'reason' => 'fixture', 'source' => 'staff']);
}

function optedOut(object $s, string $customerId): void
{
    DB::table('customer_identities')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $s->tenant, 'customer_id' => $customerId, 'type' => 'phone', 'value' => '+251900000601', 'source' => 'staff', 'metadata' => '{}', 'channel' => 'phone', 'external_user_id' => '+251900000601']);
    DB::table('sms_optouts')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $s->tenant, 'phone' => '+251900000601', 'source' => 'inbound_stop']);
}

it('nothing else is touched, and what staff entered on the first profile is counted and stays', function (): void {
    $other = accountWithAProfile();
    $theirs = standsOn($other, $other->account, '900000601'); // the same person, in another company

    $s = accountWithAProfile();
    $wrong = standsOn($s, $s->account, '900000601');
    $right = [
        'the account with itself' => standsOn($s, $s->account, REPAIR_ACCOUNT),
        'a group' => standsOn($s, $s->account, '-100900000'),
        'the person\'s own' => standsOn($s, telegramPerson('900000606', 'Fixture Other'), '900000606'),
        'another channel' => anotherConversation($s->tenant, '', $s->account),
    ];
    // Staff have made the account and this person one profile: then the chat stands right.
    DB::table('customer_identities')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $s->tenant, 'customer_id' => $s->account, 'type' => 'telegram', 'value' => '900000607', 'source' => 'channel_auto', 'metadata' => '{}', 'channel' => 'telegram', 'external_user_id' => '900000607']);
    $right['one profile'] = standsOn($s, $s->account, '900000607');
    $owners = array_map(static fn (Conversation $chat): string => (string) $chat->customer_id, $right);
    DB::table('customer_notes')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $s->tenant, 'customer_id' => $s->account, 'author_id' => User::factory()->create()->identifier(), 'body' => 'fixture note']);

    expect(repairChats($s)['says'])->toContain('2 chat(s) went to the person of the chat')->toContain("company {$s->tenant}: 1 chat(s) to look at, on 1 profile(s), of which 1 keep what staff entered");

    expect($wrong->refresh()->customer_id)->not->toBe($s->account)
        ->and(array_map(static fn (Conversation $chat): string => (string) $chat->refresh()->customer_id, $right))->toBe($owners)
        ->and(DB::table('customer_notes')->sole()->customer_id)->toBe($s->account);
    bindTenant($other->tenant);
    expect($theirs->refresh()->customer_id)->not->toBe($other->account)->not->toBe($wrong->customer_id)
        ->toBe(DB::table('customer_identities')->where('value', '900000601')->sole()->customer_id);
});

it('a profile that somebody else works on is left alone, and the run says so', function (): void {
    $s = accountWithAProfile();
    $chat = standsOn($s, $s->account, '900000601');
    config(['database.connections.pgsql_second' => config('database.connections.pgsql')]);
    $before = whoOwnsWhat();
    DB::connection('pgsql_second')->selectOne('SELECT pg_advisory_lock(?, hashtext(?))', [0x6D726765, $s->account]);
    $busy = repairChats($s);
    expect($busy['code'])->toBe(1)->and($busy['says'])->toContain('could not be moved now, please run the command again')->and(whoOwnsWhat())->toBe($before);
    DB::purge('pgsql_second');

    expect(repairChats($s))->toMatchArray(['code' => 0])->and($chat->refresh()->customer_id)->not->toBe($s->account);
});

function secondSession(object $s, string $act, array $arguments): Process
{
    $process = new Process([PHP_BINARY, 'tests/Support/act-on-a-customer.php', $act, $s->tenant, json_encode($arguments, JSON_THROW_ON_ERROR)], base_path(), timeout: 60);
    $process->start();
    test()->processes = [...test()->processes, $process];

    return $process;
}

/** @return array<string, mixed> */
function saidAtTheEnd(Process $process): array
{
    $process->wait();
    $lines = explode("\n", trim($process->getOutput()));

    return (array) json_decode((string) end($lines), true) + ($process->isSuccessful() ? [] : ['error' => $process->getErrorOutput()]);
}

it('the person writes for the first time after the list was read: nothing is saved now, the next run moves the chat', function (): void {
    $s = accountWithAProfile();
    $chat = standsOn($s, $s->account, '900000601');
    commitFixtures();
    $seen = app(ChatCustomerRepair::class)->find()[0];
    $person = telegramPerson('900000601', 'Fixture Hanna');
    $before = whoOwnsWhat();

    expect(fn () => app(ChatCustomerRepair::class)->move($seen))->toThrow(MergeRunning::class)
        ->and(whoOwnsWhat())->toBe($before)
        ->and(repairChats($s)['code'])->toBe(0)->and($chat->refresh()->customer_id)->toBe($person);
});

it('the person writes for the first time while the profile is made for them: nothing is saved now', function (): void {
    $s = accountWithAProfile();
    $chat = standsOn($s, $s->account, '900000601');
    commitFixtures();
    $wrote = false;
    DB::connection()->beforeExecuting(function (string $sql) use ($s, &$wrote): void {
        if (! $wrote && str_contains($sql, 'INSERT INTO customer_identities')) {
            $wrote = true;
            expect(saidAtTheEnd(secondSession($s, 'message', ['user' => '900000601', 'bot' => 'another_bot', 'name' => 'Fixture Hanna'])))->toHaveKey('id');
        }
    });
    $seen = app(ChatCustomerRepair::class)->find()[0];

    expect(fn () => app(ChatCustomerRepair::class)->move($seen))->toThrow(MergeRunning::class)
        ->and($wrote)->toBeTrue()->and($chat->refresh()->customer_id)->toBe($s->account)
        ->and(repairChats($s)['code'])->toBe(0)
        ->and(app(CustomerNames::class)->of((string) $chat->refresh()->customer_id))->toBe('Fixture Hanna')
        ->and(DB::table('customers')->count())->toBe(2);
});

/** End our own session at the first COMMIT of a repair: saved, and nobody tells us, or not saved. */
function loseTheAnswer(bool $saved, bool &$lost): void
{
    config(['database.connections.pgsql_second' => config('database.connections.pgsql')]);
    Event::listen(TransactionCommitting::class, function (TransactionCommitting $event) use ($saved, &$lost): void {
        if ($lost || $event->connection->getName() !== 'pgsql') {
            return;
        }
        $lost = true;
        $pdo = DB::connection()->getPdo();
        $session = $pdo->query('SELECT pg_backend_pid()')->fetchColumn();
        if ($saved) {
            $pdo->commit();
        }
        DB::connection('pgsql_second')->select('SELECT pg_terminate_backend(?, 5000)', [$session]);
    });
}

it('the database goes away at the end of a chat: the output says what is saved, and the other chats go on', function (bool $saved): void {
    $s = accountWithAProfile();
    $one = standsOn($s, $s->account, '900000601');
    $two = standsOn($s, $s->account, '900000602');
    commitFixtures();
    $lost = false;
    loseTheAnswer($saved, $lost);

    $run = repairChats($s);

    expect($lost)->toBeTrue()->and($run['code'])->toBe($saved ? 0 : 1)
        ->and($run['says'])->toContain($saved ? '2 chat(s) went to the person of the chat' : '1 chat(s) went to the person of the chat')
        ->toContain("chat {$one->identifier()}: ".($saved ? 'went with 2 ticket(s)' : 'could not be moved now'))
        ->and($one->refresh()->customer_id !== $s->account)->toBe($saved)
        ->and($two->refresh()->customer_id)->not->toBe($s->account);
    expect(repairChats($s)['code'])->toBe(0)->and($one->refresh()->customer_id)->not->toBe($s->account)
        ->and(DB::table('audit_log')->where('action_key', 'conversation.customer_corrected')->count())->toBe(2);
})->with(['saved' => true, 'not saved' => false]);

it('when nobody can say whether a chat was saved, the run still tells what it did before', function (): void {
    $s = accountWithAProfile();
    $one = standsOn($s, $s->account, '900000601');
    $two = standsOn($s, $s->account, '900000602');
    commitFixtures();
    $moves = 0;
    DB::connection()->beforeExecuting(function (string $sql) use (&$moves): void {
        if (str_contains($sql, 'WITH account AS') && DB::transactionLevel() === 0 && ++$moves > 2) {
            throw new PDOException('fixture: the database is away');
        }
    });

    $run = repairChats($s);

    expect($run['code'])->toBe(1)->and($run['says'])->toContain("chat {$one->identifier()}: went with 2 ticket(s)")
        ->toContain("chat {$two->identifier()}: could not be moved now")->toContain('1 chat(s) went to the person of the chat, 0 for a person to look at, 1 to try again');
});

it('a gambling-help mark that is set at the same moment counts: the chat stays where it is', function (): void {
    $s = accountWithAProfile();
    $chat = standsOn($s, $s->account, '900000601');
    $actor = User::factory()->create()->identifier();
    commitFixtures();
    $seen = app(ChatCustomerRepair::class)->find();
    expect($seen)->toHaveCount(1)->and($seen[0]->forAPerson)->toBeFalse();

    // The mark is written and not saved yet when the repair begins; it is saved when the repair waits for it.
    $flag = secondSession($s, 'flag', ['customer' => $s->account, 'actor' => $actor, 'stand_after_sql' => 'update "customers"', 'until' => 'somebody waits']);
    $flag->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'standing'));

    expect(app(ChatCustomerRepair::class)->move($seen[0]))->toBeNull()
        ->and(saidAtTheEnd($flag))->toHaveKey('id')->toHaveKey('waited', true)
        ->and($chat->refresh()->customer_id)->toBe($s->account)
        ->and(DB::table('customers')->where('id', $s->account)->value('rg_flag'))->toBeTrue();
});

it('a message that comes at the same moment waits and names the person\'s profile', function (): void {
    $s = accountWithAProfile();
    $chat = standsOn($s, $s->account, '900000601');
    $person = telegramPerson('900000601', 'Fixture Hanna');
    commitFixtures();
    $message = null;
    $waited = false;
    DB::listen(function (object $query) use ($s, &$message, &$waited): void {
        if ($message !== null || ! str_contains($query->sql, 'update "tickets"')) {
            return;
        }
        $message = secondSession($s, 'message', ['user' => '900000601', 'bot' => 'fixture_bot']);
        $session = DB::scalar('SELECT pg_backend_pid()');
        for ($i = 0; $i < 300 && ! $waited; $i++) {
            usleep(10_000);
            $waited = (bool) DB::connection('pgsql_platform')->scalar('SELECT EXISTS (SELECT 1 FROM pg_stat_activity WHERE ? = ANY (pg_blocking_pids(pid)))', [$session]);
        }
    });

    expect(app(ChatCustomerRepair::class)->move(app(ChatCustomerRepair::class)->find()[0]))->not->toBeNull()
        ->and($waited)->toBeTrue('the message did not wait')
        ->and(saidAtTheEnd($message))->toHaveKey('chat', $chat->identifier())
        ->and($chat->refresh()->customer_id)->toBe($person)
        ->and(DB::table('messages')->sole()->author_id)->toBe($person)
        ->and(json_decode((string) DB::table('outbox')->where('name', 'message.received')->sole()->payload, true)['customer_id'])->toBe($person);
});

/** A Business chat with this number on a profile that has nothing to do with the account. */
function onSomebodyElse(object $s, ?string $line = 'conn-repair'): Conversation
{
    $chat = standsOn($s, telegramPerson('900000609', 'Fixture Sara'), '900000601');
    $chat->forceFill(['business_connection_id' => $line])->save();

    return $chat;
}

it('a Business chat on another profile than its number\'s is for a person', function (bool $numberIsKnown, bool $lineIsGone): void {
    $s = accountWithAProfile();
    $chat = onSomebodyElse($s, $lineIsGone ? null : 'conn-repair');
    if ($lineIsGone) { // the last message came in on the bot itself, an earlier one on the line
        DB::table('messages')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $s->tenant, 'conversation_id' => $chat->identifier(), 'direction' => 'in', 'author_type' => 'customer', 'kind' => 'text', 'body' => 'fixture', 'channel_meta' => '{"connection_id":"conn-repair"}']);
    }
    $numberIsKnown && telegramPerson('900000601', 'Fixture Hanna');
    commitFixtures();
    $before = whoOwnsWhat();

    foreach ([true, false] as $dryRun) {
        $run = repairChats($s, $dryRun);
        expect($run['code'])->toBe(0)->and($run['says'])->toContain("chat {$chat->identifier()}: stays, a person has to look at it")
            ->toContain('1 for a person to look at')->toContain('merge the person\'s profile into the profile the chat is on, then unlink')->not->toContain('Hanna')->not->toContain('900000');
    }
    expect(whoOwnsWhat())->toBe($before);
})->with(['its number is another profile\'s' => true, 'its number is nobody\'s' => false])->with(['now on the line' => false, 'once on the line' => true]);

it('a chat with the bot itself is not asked about, and with nothing to look at there is no advice', function (): void {
    $s = accountWithAProfile();
    onSomebodyElse($s, null);
    telegramPerson('900000601', 'Fixture Hanna');

    expect(repairChats($s, dryRun: true)['says'])->toContain('0 chat(s) to look at')->not->toContain('merge the person');
});

it('the way by hand: merge the two profiles, then unlink the person\'s Telegram account', function (): void {
    $s = accountWithAProfile();
    $chat = onSomebodyElse($s);
    $on = (string) $chat->customer_id;
    $person = telegramPerson('900000601', 'Fixture Hanna');
    $by = User::factory()->create()->identifier();
    commitFixtures();

    app(CustomerMerge::class)->merge($on, $person, [], 'fixture', $by);
    $moved = app(UnlinkIdentity::class)->unlink((string) DB::table('customer_identities')->where('value', '900000601')->value('id'), 'fixture', $by);

    expect($chat->refresh()->customer_id)->toBe($moved['new_customer_id'])->not->toBe($on)
        ->and(DB::table('tickets')->where('conversation_id', $chat->identifier())->distinct()->pluck('customer_id')->all())->toBe([$moved['new_customer_id']])
        ->and(repairChats($s)['says'])->toContain('0 chat(s) to look at');
});

it('the number of tickets and the profile are the ones of the moment, not of the list', function (bool $dryRun): void {
    $s = accountWithAProfile();
    $chat = standsOn($s, $s->account, '900000601');
    commitFixtures();
    [$asked, $person] = [0, null];
    DB::connection()->beforeExecuting(function (string $sql) use ($s, $chat, &$asked, &$person): void {
        if (str_contains($sql, 'WITH account AS') && ++$asked === 2) { // the list is there, now this chat is looked at
            inboxTicketRow($s->tenant, $chat, 'closed');
            $person = telegramPerson('900000601', 'Fixture Hanna');
        }
    });

    expect(repairChats($s, $dryRun)['says'])->toContain("chat {$chat->identifier()}: ".($dryRun ? 'would go' : 'went')." with 3 ticket(s) to profile {$person}");
})->with(['dry run' => true, 'the run' => false]);
