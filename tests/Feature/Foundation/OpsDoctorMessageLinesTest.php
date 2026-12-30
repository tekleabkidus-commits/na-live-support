<?php

declare(strict_types=1);

use App\Domain\Inbox\Status\AgentStatus;
use App\Models\User;
use App\Support\Operations\Check;
use App\Support\Operations\Finding;
use App\Support\Operations\MessageChecks;
use App\Support\Operations\TelegramChecks;
use App\Support\Tenancy\ResolutionSource;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PlatformScene;
use Tests\Support\QuietPlatform;

/*
| Doc 18 FR-18, Doc 04 FS-05, Doc 05 SEC-04 — the lines of `ops:doctor` that look at the work
| itself. Each has a case that must be told and the cases that must not: this runs every minute
| and sends emails, so a false alarm is a fault too.
*/

beforeEach(fn () => QuietPlatform::start());

/** @return array{0: string, 1: string} status, sentence */
function doctorSays(Check $check): array
{
    try {
        return ['OK', ($check->probe)()];
    } catch (Finding $finding) {
        return [$finding->isProblem ? 'PROBLEM' : ($finding->isUnclear ? 'UNCLEAR' : 'WARNING'), $finding->getMessage()];
    }
}

/** @return array{0: string, 1: string} */
function messageLine(string $name): array
{
    foreach (app(MessageChecks::class)->all() as $check) {
        if ($check->name === $name) {
            return doctorSays($check);
        }
    }

    throw new LogicException("no line {$name}");
}

/** The state of the Telegram accounts of one bot. @return array<string, array{0: string, 1: string}> */
function telegramAccountLines(string $bot): array
{
    $lines = [];
    foreach (app(TelegramChecks::class)->all() as $check) {
        if (str_starts_with($check->name, 'Telegram account ') && str_ends_with($check->name, "@{$bot}")) {
            $lines[$check->name] = doctorSays($check);
        }
    }

    return $lines;
}

function aiIs(bool $on): void
{
    config(['egress.mode' => 'app', 'egress.off' => $on ? ['sms'] : ['ai', 'sms']]);
}

/** A sign of life from the browser of this person, written by the code that writes the real one. */
function browserIsOpen(PlatformScene $scene, string $userId): void
{
    $user = new User;
    $user->forceFill(['id' => $userId]);
    app(TenantContext::class)->bind($scene->tenantId, ResolutionSource::Console);
    app(AgentStatus::class)->heartbeat($user);
    app(TenantContext::class)->clear();
}

/** @param array<string, mixed> $with */
function phone(PlatformScene $scene, string $bot, string $state, int $account = 900001234, int $minutesAgo = 60, array $with = []): string
{
    return $scene->add('telegram_business_connections', $with + [
        'bot_id' => $bot, 'connection_id' => 'fixture-'.Str::random(10), 'account_user_id' => $account, 'account_name' => 'Fixture Phone',
        'user_chat_id' => $account, 'state' => $state, 'confirmed_at' => $state === 'pending' ? null : PlatformScene::ago($minutesAgo), 'last_state_changed_at' => PlatformScene::ago($minutesAgo),
    ]);
}

/** @return array{0: string, 1: string} id, username */
function telegramBot(PlatformScene $scene, string $status = 'active'): array
{
    $username = 'fixture_'.Str::lower(Str::random(8)).'_bot';

    return [$scene->add('telegram_bots', ['telegram_bot_id' => random_int(1, 2_000_000_000), 'username' => $username, 'display_name' => 'Fixture', 'status' => $status, 'bot_token' => 'fixture']), $username];
}

it('ops:doctor tells all five faults, and never who the customer is or what was said', function (): void {
    aiIs(false);
    PlatformScene::play(function (PlatformScene $scene): void {
        $chat = $scene->chat(['display_name' => 'Fixture Private Name']);
        $scene->reply($chat, 6, with: ['body' => 'fixture private words']);
        $scene->customerWrites($chat, 6, ['body' => 'fixture private words']);
        $scene->add('message_dead_letters', ['channel' => 'telegram', 'channel_ref_id' => 'bot-1', 'payload' => '{"text":"fixture private words"}', 'error_class' => 'X', 'error_message' => 'fixture private words', 'attempts' => 3, 'status' => 'parked', 'created_at' => PlatformScene::ago(6)]);
        $scene->ticket($scene->chat(), with: ['queue_id' => $scene->queue()]);
        [$bot, $username] = telegramBot($scene);
        phone($scene, $bot, 'paused');

        Artisan::call('ops:doctor');
        $screen = Artisan::output();
        expect($screen)->toContain('PROBLEM  waiting replies: 1 reply(s) to customers are not sent, the oldest for 6 minutes.')
            ->toContain("PROBLEM  messages without a ticket: Customers wrote more than 5 minutes ago and nobody has a ticket for it. Chats: {$scene->company} (1).")
            ->toMatch("/PROBLEM  parked messages: Customer messages could not be read and wait for a person: {$scene->company} \\(1, the newest \\d\\d\\.\\d\\d\\. \\d\\d:\\d\\d\\)\\./")
            ->toContain("WARNING  waiting tickets: Tickets wait in a queue where nobody is Online: {$scene->company}, Payments (1).")
            ->toContain("PROBLEM  Telegram account ...1234 of @{$username}: It is paused")
            ->not->toContain('Private Name')->not->toContain('private words')->not->toContain('900001234');
    });
});

it('is content when all is well, and changes nothing by looking', function (): void {
    aiIs(false);
    PlatformScene::play(function (PlatformScene $scene): void {
        $chat = $scene->chat();
        $scene->customerWrites($chat, 6);
        $scene->reply($chat, 6, 'sent');
        $queue = $scene->queue();
        $scene->ticket($chat, with: ['queue_id' => $queue]);
        $agent = $scene->agent();
        $scene->add('queue_members', ['queue_id' => $queue, 'user_id' => $agent, 'kind' => 'direct']);
        [$bot, $username] = telegramBot($scene);
        phone($scene, $bot, 'active');

        browserIsOpen($scene, $agent);
        foreach (['waiting replies', 'messages without a ticket', 'parked messages', 'waiting tickets'] as $line) {
            expect(messageLine($line)[0])->toBe('OK', $line);
        }
        expect(telegramAccountLines($username))->toBe(["Telegram account ...1234 of @{$username}" => ['OK', 'connected']]);

        // The browser went silent. AgentStatus::current() would write "away" here.
        QuietPlatform::start();
        expect(messageLine('waiting tickets')[0])->toBe('WARNING')
            ->and(PlatformScene::db()->table('agent_statuses')->where('user_id', $agent)->value('status'))->toBe('online')
            ->and(PlatformScene::db()->table('outbox')->where('tenant_id', $scene->tenantId)->count())->toBe(0);
    });
});

it('waiting replies: ', function (string $expected, Closure $play): void {
    PlatformScene::play(function (PlatformScene $scene) use ($expected, $play): void {
        $play($scene, $scene->chat());
        expect(messageLine('waiting replies')[0])->toBe($expected);
    });
})->with([
    'queued for 6 minutes' => ['PROBLEM', fn (PlatformScene $s, string $chat) => $s->reply($chat, 6)],
    'queued for 4 minutes: not late yet, and nothing is over either' => ['UNCLEAR', fn (PlatformScene $s, string $chat) => $s->reply($chat, 4)],
    'queued for 2 minutes' => ['OK', fn (PlatformScene $s, string $chat) => $s->reply($chat, 2)],
    'one lost two days ago, and one that waits for 4 minutes' => ['UNCLEAR', function (PlatformScene $s, string $chat): void {
        $s->reply($chat, 2800);
        $s->reply($s->chat(), 4);
    }],
    'lost two days ago, and nobody can clear it' => ['WARNING', fn (PlatformScene $s, string $chat) => $s->reply($chat, 2800)],
    'one lost two days ago, and a new one' => ['PROBLEM', function (PlatformScene $s, string $chat): void {
        $s->reply($chat, 2800);
        $s->reply($s->chat(), 6);
    }],
    'a newer reply of this chat was sent a minute ago' => ['PROBLEM', function (PlatformScene $s, string $chat): void {
        $s->reply($chat, 60);
        $s->reply($chat, 1, 'sent');
    }],
    'the customer has just opened an older reply' => ['PROBLEM', function (PlatformScene $s, string $chat): void {
        $s->reply($chat, 90, 'delivered', ['updated_at' => PlatformScene::ago(1)]);
        $s->reply($chat, 60);
    }],
    'to be tried again, but nobody did for 6 minutes' => ['PROBLEM', fn (PlatformScene $s, string $chat) => $s->reply($chat, 60, 'failed_retryable', ['updated_at' => PlatformScene::ago(6)])],
    'to be tried again in two minutes' => ['OK', fn (PlatformScene $s, string $chat) => $s->reply($chat, 60, 'failed_retryable', ['updated_at' => PlatformScene::ago(2)])],
    'failed 9 minutes ago, and the last try comes in a minute' => ['OK', fn (PlatformScene $s, string $chat) => $s->reply($chat, 12, 'failed_retryable', ['updated_at' => PlatformScene::ago(9), 'delivery_error' => PlatformScene::nextTry(-1)])],
    'its last try was due 6 minutes ago, and nobody did it' => ['PROBLEM', fn (PlatformScene $s, string $chat) => $s->reply($chat, 20, 'failed_retryable', ['updated_at' => PlatformScene::ago(16), 'delivery_error' => PlatformScene::nextTry(6)])],
    'a reply behind one whose last try comes in a minute' => ['UNCLEAR', function (PlatformScene $s, string $chat): void {
        $s->reply($chat, 12, 'failed_retryable', ['updated_at' => PlatformScene::ago(9), 'delivery_error' => PlatformScene::nextTry(-1)]);
        $s->reply($chat, 8);
    }],
    'old, but tried again a minute ago' => ['OK', fn (PlatformScene $s, string $chat) => $s->reply($chat, 300, with: ['updated_at' => PlatformScene::ago(1)])],
    'another reply of this chat is being tried now' => ['UNCLEAR', function (PlatformScene $s, string $chat): void {
        $s->reply($chat, 7, 'failed_retryable', ['updated_at' => PlatformScene::ago(1)]);
        $s->reply($chat, 6);
    }],
    'another reply of this chat was tried long ago' => ['PROBLEM', function (PlatformScene $s, string $chat): void {
        $s->reply($chat, 60, 'sent');
        $s->reply($chat, 6);
    }],
    'the second part of a text whose first part failed' => ['OK', function (PlatformScene $s, string $chat): void {
        $s->reply($chat, 60, 'failed_final', PlatformScene::part('fixture', 0));
        $s->reply($chat, 60, 'queued', PlatformScene::part('fixture', 1));
    }],
    'the second part of a text whose first part was sent' => ['PROBLEM', function (PlatformScene $s, string $chat): void {
        $s->reply($chat, 60, 'sent', PlatformScene::part('fixture', 0));
        $s->reply($chat, 60, 'queued', PlatformScene::part('fixture', 1));
    }],
    'a reply behind a text part that failed 8 minutes ago' => ['UNCLEAR', function (PlatformScene $s, string $chat): void {
        $s->reply($chat, 8, 'failed_final', PlatformScene::part('fixture', 0));
        $s->reply($chat, 7);
    }],
    'a reply behind a text part that failed 12 minutes ago' => ['PROBLEM', function (PlatformScene $s, string $chat): void {
        $s->reply($chat, 12, 'failed_final', PlatformScene::part('fixture', 0));
        $s->reply($chat, 7);
    }],
    'a blocked chat' => ['OK', fn (PlatformScene $s) => $s->reply($s->chat(state: 'blocked'), 60)],
    'a company that is stopped' => ['OK', function (PlatformScene $s, string $chat): void {
        $s->reply($chat, 60);
        $s->become('suspended');
    }],
    'lost two days ago, in a company that was started again' => ['WARNING', function (PlatformScene $s, string $chat): void {
        $s->reply($chat, 2800);
        $s->become('suspended');
        $s->become('active', 6);
    }],
    'one being tried, and one lost in another chat' => ['PROBLEM', function (PlatformScene $s, string $chat): void {
        $s->reply($chat, 7, 'failed_retryable', ['updated_at' => PlatformScene::ago(1)]);
        $s->reply($chat, 6);
        $s->reply($s->chat(), 6);
    }],
    'a company that was started again 2 minutes ago' => ['OK', function (PlatformScene $s, string $chat): void {
        $s->reply($chat, 60);
        $s->become('suspended');
        $s->become('active', 2);
    }],
]);

it('messages without a ticket: ', function (string $expected, bool $ai, Closure $play): void {
    aiIs($ai);
    PlatformScene::play(function (PlatformScene $scene) use ($expected, $play): void {
        $play($scene, $scene->chat());
        expect(messageLine('messages without a ticket')[0])->toBe($expected);
    });
})->with([
    'none after 6 minutes' => ['PROBLEM', false, fn (PlatformScene $s, string $chat) => $s->customerWrites($chat, 6)],
    'none after 4 minutes' => ['OK', false, fn (PlatformScene $s, string $chat) => $s->customerWrites($chat, 4)],
    'a message of yesterday, still without a ticket' => ['WARNING', false, fn (PlatformScene $s, string $chat) => $s->customerWrites($chat, 1500)],
    'a message of three days ago' => ['OK', false, fn (PlatformScene $s, string $chat) => $s->customerWrites($chat, 4400)],
    'an old message, and a new one with no ticket either' => ['PROBLEM', false, function (PlatformScene $s, string $chat): void {
        $s->customerWrites($chat, 60);
        $s->customerWrites($chat, 1);
    }],
    'the fixed help text went out, its ticket did not come' => ['PROBLEM', true, function (PlatformScene $s, string $chat): void {
        $s->customerWrites($chat, 60);
        $s->reply($chat, 59, 'sent', ['author_type' => 'ai', 'client_idempotency_key' => 'rg-override:018f6b2e-0000-7000-8000-0000000000aa']);
    }],
    'an open ticket' => ['OK', false, function (PlatformScene $s, string $chat): void {
        $s->customerWrites($chat, 60);
        $s->ticket($chat, 'pending_customer');
    }],
    'resolved after the message' => ['OK', false, function (PlatformScene $s, string $chat): void {
        $s->customerWrites($chat, 60);
        $s->ticket($chat, 'resolved', ['resolved_at' => PlatformScene::ago(30)]);
    }],
    'resolved before the message, and not opened again' => ['PROBLEM', false, function (PlatformScene $s, string $chat): void {
        $s->customerWrites($chat, 60);
        $s->ticket($chat, 'resolved', ['resolved_at' => PlatformScene::ago(90)]);
    }],
    'resolved before the message, closed by itself after it' => ['PROBLEM', false, function (PlatformScene $s, string $chat): void {
        $s->customerWrites($chat, 60);
        $s->ticket($chat, 'closed', ['resolved_at' => PlatformScene::ago(90), 'closed_at' => PlatformScene::ago(30)]);
    }],
    'closed as spam after the message' => ['OK', false, function (PlatformScene $s, string $chat): void {
        $s->customerWrites($chat, 60);
        $s->ticket($chat, 'spam', ['spam_marked_at' => PlatformScene::ago(30)]);
    }],
    'only open linked work, which is not about the message' => ['PROBLEM', false, function (PlatformScene $s, string $chat): void {
        $s->customerWrites($chat, 60);
        $s->ticket($chat, 'open', ['linked_work' => true, 'origin_ticket_id' => $s->ticket($s->chat())]);
    }],
    'a ticket that a merge of two customers marked as linked work (Doc 08 FR-12), resolved after the message' => ['OK', false, function (PlatformScene $s, string $chat): void {
        $s->customerWrites($chat, 60);
        $s->ticket($chat, 'resolved', ['linked_work' => true, 'resolved_at' => PlatformScene::ago(30)]);
    }],
    'such a ticket, resolved before the message, and not opened again' => ['PROBLEM', false, function (PlatformScene $s, string $chat): void {
        $s->customerWrites($chat, 60);
        $s->ticket($chat, 'resolved', ['linked_work' => true, 'resolved_at' => PlatformScene::ago(90)]);
    }],
    'linked work into which the ticket of the chat was merged' => ['OK', false, function (PlatformScene $s, string $chat): void {
        $linked = $s->ticket($chat, 'open', ['linked_work' => true, 'origin_ticket_id' => $s->ticket($s->chat())]);
        $s->ticket($chat, 'closed', ['closed_at' => PlatformScene::ago(90), 'merged_into' => $linked]);
        $s->customerWrites($chat, 60);
    }],
    'linked work that is the open ticket of the chat' => ['OK', false, function (PlatformScene $s, string $chat): void {
        $s->customerWrites($chat, 60);
        $ticket = $s->ticket($chat, 'open', ['linked_work' => true, 'origin_ticket_id' => $s->ticket($s->chat())]);
        DB::connection('pgsql_platform')->update('UPDATE conversations SET open_ticket_id = ? WHERE id = ?', [$ticket, $chat]);
    }],
    'the ticket of another chat does not count' => ['PROBLEM', false, function (PlatformScene $s, string $chat): void {
        $s->customerWrites($chat, 60);
        $s->ticket($s->chat());
    }],
    'a blocked customer' => ['OK', false, fn (PlatformScene $s) => $s->customerWrites($s->chat(['blocked' => true]), 60)],
    'a blocked chat' => ['OK', false, fn (PlatformScene $s) => $s->customerWrites($s->chat(state: 'blocked'), 60)],
    'a message kept apart for safety' => ['OK', false, fn (PlatformScene $s, string $chat) => $s->customerWrites($chat, 60, ['quarantined' => true])],
    'a company that is stopped' => ['OK', false, function (PlatformScene $s, string $chat): void {
        $s->customerWrites($chat, 60);
        $s->become('suspended');
    }],
    'AI is on and nobody answered' => ['PROBLEM', true, fn (PlatformScene $s, string $chat) => $s->customerWrites($chat, 6)],
    'AI is on and answered' => ['OK', true, function (PlatformScene $s, string $chat): void {
        $s->customerWrites($chat, 60);
        $s->reply($chat, 59, 'sent', ['author_type' => 'ai']);
    }],
    'AI is off, and an answer is no ticket' => ['PROBLEM', false, function (PlatformScene $s, string $chat): void {
        $s->customerWrites($chat, 60);
        $s->reply($chat, 59, 'sent', ['author_type' => 'ai']);
    }],
    'AI answered, and was switched off after that' => ['OK', false, function (PlatformScene $s, string $chat): void {
        $s->customerWrites($chat, 60);
        $s->reply($chat, 59, 'sent', ['author_type' => 'ai']);
        $s->add('ai_decisions', ['surface' => 'chatbot', 'task' => 'chatbot_turn', 'provider' => 'fixture', 'model' => 'fixture', 'layer_hashes' => '{}', 'conversation_id' => $chat, 'action' => 'answer', 'created_at' => PlatformScene::ago(59)]);
    }],
    'AI is on, but the answer never arrived' => ['PROBLEM', true, function (PlatformScene $s, string $chat): void {
        $s->customerWrites($chat, 60);
        $s->reply($chat, 59, 'failed_final', ['author_type' => 'ai']);
    }],
    'AI is on, and only a note was written' => ['PROBLEM', true, function (PlatformScene $s, string $chat): void {
        $s->customerWrites($chat, 60);
        $s->reply($chat, 59, 'sent', ['kind' => 'note', 'is_internal' => true]);
    }],
    'AI is on and said only that it cannot read this' => ['PROBLEM', true, function (PlatformScene $s, string $chat): void {
        $s->customerWrites($chat, 60);
        $s->reply($chat, 59, 'sent', ['author_type' => 'ai', 'client_idempotency_key' => 'unsupported:fixture']);
    }],
    'AI is on and stopped spam' => ['OK', true, function (PlatformScene $s, string $chat): void {
        $s->customerWrites($chat, 60);
        $s->add('ai_decisions', ['surface' => 'chatbot', 'task' => 'chatbot_turn', 'provider' => 'fixture', 'model' => 'fixture', 'layer_hashes' => '{}', 'conversation_id' => $chat, 'action' => 'spam_stop', 'created_at' => PlatformScene::ago(59)]);
    }],
]);

/** A message that nobody could read. */
function parkedMessage(PlatformScene $scene, int $minutesAgo = 0, string $status = 'parked'): void
{
    $scene->add('message_dead_letters', ['channel' => 'telegram', 'channel_ref_id' => 'bot-1', 'payload' => '{}', 'error_class' => 'X', 'error_message' => 'x', 'attempts' => 3, 'status' => $status, 'created_at' => PlatformScene::ago($minutesAgo)]);
}

it('parked messages: ', function (string $expected, Closure $play): void {
    PlatformScene::play(function (PlatformScene $scene) use ($expected, $play): void {
        $play($scene);
        expect(messageLine('parked messages')[0])->toBe($expected);
    });
})->with([
    'one waits for a person' => ['PROBLEM', fn (PlatformScene $s) => parkedMessage($s)],
    'it was driven again' => ['OK', fn (PlatformScene $s) => parkedMessage($s, status: 'redriven')],
    'a company that is stopped' => ['OK', function (PlatformScene $s): void {
        parkedMessage($s);
        $s->become('suspended');
    }],
    'one that nobody can read, for 25 hours' => ['WARNING', fn (PlatformScene $s) => parkedMessage($s, 1500)],
    'an old one, and one of today' => ['PROBLEM', function (PlatformScene $s): void {
        parkedMessage($s, 1500);
        parkedMessage($s, 60);
    }],
    'an old one here, and one of today in another company' => ['PROBLEM', function (PlatformScene $s): void {
        parkedMessage($s, 1500);
        parkedMessage(PlatformScene::company(), 60);
    }],
]);

it('says how many messages are parked, and when the newest came, on the clock of that company', function (): void {
    PlatformScene::play(function (PlatformScene $scene): void {
        PlatformScene::db()->table('tenants')->where('id', $scene->tenantId)->update(['timezone_name' => 'Africa/Addis_Ababa']);
        parkedMessage($scene, 1500);
        parkedMessage($scene, 60);
        $newest = PlatformScene::db()->scalar("SELECT to_char(max(created_at) AT TIME ZONE 'Africa/Addis_Ababa', 'DD.MM. HH24:MI') FROM message_dead_letters WHERE tenant_id = ?", [$scene->tenantId]);
        expect(messageLine('parked messages')[1])->toContain("{$scene->company} (2, the newest {$newest})");
    });
});

it('waiting tickets: ', function (string $expected, Closure $play): void {
    PlatformScene::play(function (PlatformScene $scene) use ($expected, $play): void {
        $queue = $scene->queue();
        $scene->ticket($scene->chat(), with: ['queue_id' => $queue]);
        $play($scene, $queue);
        expect(messageLine('waiting tickets')[0])->toBe($expected);
    });
})->with([
    'the queue has no members' => ['WARNING', fn () => null],
    'the only member is Away' => ['WARNING', function (PlatformScene $s, string $queue): void {
        $agent = $s->agent('away');
        $s->add('queue_members', ['queue_id' => $queue, 'user_id' => $agent, 'kind' => 'direct']);
        browserIsOpen($s, $agent);
    }],
    'Online, but not in this queue' => ['WARNING', fn (PlatformScene $s) => browserIsOpen($s, $s->agent())],
    'Online, but the account is closed' => ['WARNING', function (PlatformScene $s, string $queue): void {
        $agent = $s->agent('online', ['disabled_at' => PlatformScene::ago(5)]);
        $s->add('queue_members', ['queue_id' => $queue, 'user_id' => $agent, 'kind' => 'direct']);
        browserIsOpen($s, $agent);
    }],
    'one of two members is Online' => ['OK', function (PlatformScene $s, string $queue): void {
        foreach ([true, false] as $open) {
            $agent = $s->agent();
            $s->add('queue_members', ['queue_id' => $queue, 'user_id' => $agent, 'kind' => 'direct']);
            if ($open) {
                browserIsOpen($s, $agent);
            }
        }
    }],
    'a member through a team is Online' => ['OK', function (PlatformScene $s, string $queue): void {
        $agent = $s->agent();
        $team = $s->add('teams', ['name' => 'Fixture']);
        $s->add('team_members', ['team_id' => $team, 'user_id' => $agent]);
        $s->add('queue_teams', ['team_id' => $team, 'queue_id' => $queue]);
        browserIsOpen($s, $agent);
    }],
    'a member for a limited time whose time is over' => ['WARNING', function (PlatformScene $s, string $queue): void {
        $agent = $s->agent();
        $grant = $s->add('user_permission_overrides', ['user_id' => $agent, 'permission' => 'tickets.view', 'effect' => 'allow', 'granted_by' => $agent, 'reason' => 'fixture']);
        $s->add('queue_members', ['queue_id' => $queue, 'user_id' => $agent, 'kind' => 'temporary', 'override_id' => $grant, 'expires_at' => PlatformScene::ago(1)]);
        browserIsOpen($s, $agent);
    }],
    'every ticket has somebody or is finished' => ['OK', function (PlatformScene $s, string $queue): void {
        PlatformScene::db()->table('tickets')->where('queue_id', $queue)->update(['assignee_id' => $s->agent('offline')]);
        $s->ticket($s->chat(), 'resolved', ['queue_id' => $queue]);
    }],
    'a company that is stopped' => ['OK', fn (PlatformScene $s) => $s->become('suspended')],
]);

it('Telegram account: ', function (?string $expected, Closure $play): void {
    PlatformScene::play(function (PlatformScene $scene) use ($expected, $play): void {
        [$bot, $username] = telegramBot($scene);
        $play($scene, $bot);
        expect(array_column(telegramAccountLines($username), 0))->toBe($expected === null ? [] : [$expected]);
    });
})->with([
    'active' => ['OK', fn (PlatformScene $s, string $bot) => phone($s, $bot, 'active')],
    'paused' => ['PROBLEM', fn (PlatformScene $s, string $bot) => phone($s, $bot, 'paused', minutesAgo: 1)],
    'connected again, and waits 11 minutes for a yes' => ['PROBLEM', function (PlatformScene $s, string $bot): void {
        phone($s, $bot, 'revoked', minutesAgo: 3000);
        phone($s, $bot, 'pending', minutesAgo: 11);
    }],
    'connected again, and waits 9 minutes for a yes' => ['UNCLEAR', function (PlatformScene $s, string $bot): void {
        phone($s, $bot, 'revoked', minutesAgo: 3000);
        phone($s, $bot, 'pending', minutesAgo: 9);
    }],
    'connected again, but does not allow answers' => ['PROBLEM', function (PlatformScene $s, string $bot): void {
        phone($s, $bot, 'revoked', minutesAgo: 3000);
        phone($s, $bot, 'paused', minutesAgo: 1, with: ['confirmed_at' => null]);
    }],
    'disconnected for 23 hours' => ['PROBLEM', fn (PlatformScene $s, string $bot) => phone($s, $bot, 'revoked', minutesAgo: 1380)],
    'disconnected for 25 hours, perhaps on purpose' => ['WARNING', fn (PlatformScene $s, string $bot) => phone($s, $bot, 'revoked', minutesAgo: 1500)],
    'disconnected today, and once before' => ['PROBLEM', function (PlatformScene $s, string $bot): void {
        phone($s, $bot, 'revoked', minutesAgo: 60);
        phone($s, $bot, 'revoked', minutesAgo: 3000);
    }],
    'disconnected and connected again' => ['OK', function (PlatformScene $s, string $bot): void {
        phone($s, $bot, 'revoked');
        phone($s, $bot, 'active');
    }],
    'disconnected, and active only at a bot no longer in use' => ['PROBLEM', function (PlatformScene $s, string $bot): void {
        phone($s, $bot, 'revoked');
        [$archived] = telegramBot($s, 'archived');
        phone($s, $archived, 'active');
    }],
    'a stranger who waits for a yes' => [null, fn (PlatformScene $s, string $bot) => phone($s, $bot, 'pending', minutesAgo: 600)],
    'somebody we never said yes to' => [null, fn (PlatformScene $s, string $bot) => phone($s, $bot, 'revoked', with: ['confirmed_at' => null])],
    'somebody we never said yes to, who does not allow answers' => [null, fn (PlatformScene $s, string $bot) => phone($s, $bot, 'paused', with: ['confirmed_at' => null])],
    'a bot no longer in use' => [null, function (PlatformScene $s, string $bot): void {
        phone($s, $bot, 'paused');
        PlatformScene::db()->table('telegram_bots')->where('id', $bot)->update(['status' => 'archived']);
    }],
    'a company that is stopped' => [null, function (PlatformScene $s, string $bot): void {
        phone($s, $bot, 'paused');
        $s->become('suspended');
    }],
]);

it('gives each Telegram account a line of its own, so an old fault does not hide a new one', function (): void {
    PlatformScene::play(function (PlatformScene $scene): void {
        [$bot, $username] = telegramBot($scene);
        phone($scene, $bot, 'revoked', 900001111);
        phone($scene, $bot, 'active', 900002222);
        expect(array_map(static fn (array $line): string => $line[0], telegramAccountLines($username)))
            ->toBe(["Telegram account ...1111 of @{$username}" => 'PROBLEM', "Telegram account ...2222 of @{$username}" => 'OK']);
    });
});
