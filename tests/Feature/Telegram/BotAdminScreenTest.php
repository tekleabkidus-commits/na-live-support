<?php

declare(strict_types=1);

use App\Domain\Rbac\RoleSeeder;
use App\Domain\Rbac\RoleTemplates;
use App\Domain\Telegram\Api\TelegramApi;
use App\Domain\Telegram\Api\TelegramTransportError;
use App\Domain\Telegram\Connections\ConnectionLifecycle;
use App\Models\Role;
use App\Models\TelegramBot;
use App\Models\Tenant;
use App\Models\TenantKey;
use App\Models\User;
use App\Support\Rbac\CapabilityCacheInvalidator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Adapters\FakeTelegramServer;

/*
|--------------------------------------------------------------------------
| Doc 05 FR-01/FR-03/FR-04/FR-07, SEC-01/SEC-04, EC-01/EC-02 — connecting a bot and
| deciding on a support account THROUGH THE DOORS THE SCREENS PRESS (owner ruling).
|--------------------------------------------------------------------------
|
| Before this file every one of these five doors answered an error on success in
| testing: they declared an audit entry nobody wrote.
*/

const ADMIN_BOT_TOKEN = '8144038607:FAKECREDadminscreenadminscreenadmin00';
const ADMIN_BOT_TOKEN_2 = '8144038607:FAKECREDadminscreenadminscreenadmin22';

/** @return array{0: Tenant, 1: User, 2: FakeTelegramServer} */
function telegramAdmin(string $role = RoleTemplates::SUPER_ADMIN, string $locale = 'en'): array
{
    $tenant = createTenant();
    app(RoleSeeder::class)->seed();
    $user = User::factory()->create(['locale' => $locale]);
    $user->forceFill(['role_id' => Role::query()->where('name', $role)->firstOrFail()->identifier(), 'password_set_at' => '2026-01-01T00:00:00Z'])->save();
    app(CapabilityCacheInvalidator::class)->forgetUser($user);
    activateTenant($tenant);
    bindTenant($tenant);

    config(['telegram.webhook_base' => 'https://dev.fixture.example']);
    $telegram = new FakeTelegramServer;
    app()->instance(TelegramApi::class, $telegram);

    return [$tenant, $user, $telegram];
}

/** One request to an admin door; the tenant is bound again afterwards for the assertions. */
function telegramDoor(Tenant $tenant, User $user, string $method, string $path, array $body = []): TestResponse
{
    $response = test()->actingAs($user, 'staff')->json($method, 'https://localhost/api/staff/admin/telegram/'.$path, $body);
    bindTenant($tenant);

    return $response;
}

function telegramPage(Tenant $tenant, User $user, string $path): array
{
    $props = test()->actingAs($user, 'staff')->get('https://localhost'.$path)->assertOk()->viewData('page')['props'];
    bindTenant($tenant);

    return $props;
}

function connectBot(Tenant $tenant, User $user, string $mode = 'direct', string $token = ADMIN_BOT_TOKEN): TestResponse
{
    return telegramDoor($tenant, $user, 'POST', 'bots', ['bot_token' => $token, 'mode' => $mode]);
}

/** @return array<string, mixed> */
function supportAccount(string $id, bool $canReply = true, bool $enabled = true): array
{
    return [
        'id' => $id, 'user' => ['id' => 700700, 'first_name' => 'Fixture', 'last_name' => 'Support', 'username' => 'fixture_support'],
        'user_chat_id' => 700700, 'date' => 1754700000, 'is_enabled' => $enabled, 'can_reply' => $canReply, 'rights' => ['can_reply' => $canReply],
    ];
}

function connectionState(string $id): ?string
{
    $state = DB::table('telegram_business_connections')->where('connection_id', $id)->value('state');

    return is_string($state) ? $state : null;
}

/** @return list<array{action_key: string, actor_id: string|null, payload: string}> */
function telegramTrail(): array
{
    return DB::table('audit_log')->where('action_key', 'like', 'telegram.%')->orderBy('id')
        ->get(['action_key', 'actor_id', 'payload'])->map(fn (object $row): array => (array) $row)->all();
}

function pressKeyIsLive(string $keyId): bool
{
    return TenantKey::query()->whereKey($keyId)->value('revoked_at') === null;
}

it('FR-01: connecting a bot makes it live — it is on the page, its webhook takes a customer message, and the action is audited', function (): void {
    [$tenant, $admin, $telegram] = telegramAdmin();

    connectBot($tenant, $admin)->assertCreated()->assertJsonPath('webhook_verified', true)->assertJsonPath('bot.username', 'fixture_admin_bot');

    $props = telegramPage($tenant, $admin, '/admin/telegram/bots');
    expect($props['bots'])->toHaveCount(1)
        ->and($props['bots'][0])->toMatchArray(['username' => 'fixture_admin_bot', 'display_name' => 'Fixture Bot', 'mode' => 'direct', 'status' => 'active', 'connections' => 0]);

    // Exactly the address and secret Telegram was given, used the way Telegram uses them.
    $hook = $telegram->webhooks[ADMIN_BOT_TOKEN];
    test()->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => $hook['secret_token']])
        ->postJson('https://localhost'.parse_url($hook['url'], PHP_URL_PATH), [
            'update_id' => 1, 'message' => ['message_id' => 1, 'date' => 1754700000, 'text' => 'hello',
                'from' => ['id' => 555, 'is_bot' => false, 'first_name' => 'Fixture Player'], 'chat' => ['id' => 555, 'type' => 'private']],
        ])->assertStatus(202);

    bindTenant($tenant);
    $trail = telegramTrail();
    expect($trail)->toHaveCount(1)
        ->and($trail[0]['action_key'])->toBe('telegram.bot_registered')
        ->and($trail[0]['actor_id'])->toBe($admin->identifier())
        ->and(json_decode($trail[0]['payload'], true))->toMatchArray(['route' => 'telegram.bots.store', 'username' => 'fixture_admin_bot', 'mode' => 'direct', 'verified' => true]);
});

it('SEC-01: the token is in no answer, no page, no audit row, no event and no log line — on success and on every refusal', function (): void {
    [$tenant, $admin, $telegram] = telegramAdmin();
    $lines = [];
    Log::listen(function (Illuminate\Log\Events\MessageLogged $line) use (&$lines): void {
        $lines[] = $line->message.json_encode($line->context, JSON_PARTIAL_OUTPUT_ON_ERROR);
    });
    $seen = [];

    foreach ([401, 429, 500] as $code) {
        $telegram->failing('getMe', $code);
        $seen[] = connectBot($tenant, $admin)->getContent();
    }
    $telegram->failing('getMe', null);
    $telegram->failing('setWebhook', 400);
    $seen[] = connectBot($tenant, $admin)->assertStatus(503)->getContent();
    $telegram->failing('setWebhook', null);
    $seen[] = telegramDoor($tenant, $admin, 'POST', 'bots', ['bot_token' => ADMIN_BOT_TOKEN.'!', 'mode' => 'direct'])->assertStatus(422)->getContent();
    $seen[] = connectBot($tenant, $admin)->assertCreated()->getContent();
    $botId = (string) TelegramBot::query()->sole()->getKey();
    $seen[] = telegramDoor($tenant, $admin, 'POST', "bots/{$botId}/re-register")->assertOk()->getContent();
    $seen[] = json_encode(telegramPage($tenant, $admin, '/admin/telegram/bots'));
    $seen[] = telegramDoor($tenant, $admin, 'DELETE', "bots/{$botId}")->assertOk()->getContent();
    $seen[] = json_encode(DB::table('audit_log')->get());
    $seen[] = json_encode(DB::table('outbox')->get());
    $seen[] = json_encode(DB::table('telegram_bots')->get());

    expect($lines)->not->toBeEmpty('the refusals must reach the log, or this proves nothing');
    foreach ([...$seen, ...$lines] as $text) {
        expect($text)->not->toContain('FAKECRED');
    }
});

it('FR-01: every refusal says what to do, in the reader\'s language, and connects nothing', function (string $locale): void {
    [$tenant, $admin, $telegram] = telegramAdmin(locale: $locale);
    $words = fn (string $key): string => (string) trans('telegram.error.'.$key, [], $locale);

    telegramDoor($tenant, $admin, 'POST', 'bots', ['bot_token' => 'not a token', 'mode' => 'direct'])
        ->assertStatus(422)->assertJsonPath('errors.bot_token.0', $words('token_format'));
    telegramDoor($tenant, $admin, 'POST', 'bots', ['bot_token' => ADMIN_BOT_TOKEN, 'mode' => 'other'])
        ->assertStatus(422)->assertJsonPath('errors.mode.0', $words('mode'));
    expect($telegram->methods)->toBe([], 'a malformed token must not be sent to Telegram');

    foreach ([401 => 'token_rejected', 404 => 'token_rejected'] as $code => $key) {
        $telegram->failing('getMe', $code);
        connectBot($tenant, $admin)->assertStatus(422)->assertJsonPath('errors.bot_token.0', $words($key))->assertJsonPath('code', 'validation_failed');
    }
    foreach ([429 => 'busy', 502 => 'unreachable'] as $code => $key) {
        $telegram->failing('getMe', $code);
        connectBot($tenant, $admin)->assertStatus(503)->assertJsonPath('detail', $words($key))->assertJsonPath('code', 'telegram_unavailable')
            ->assertJsonPath('title', trans('foundation.error.telegram_unavailable', [], $locale));
    }
    $telegram->failing('getMe', fn () => TelegramTransportError::forMethod('getMe', 'ConnectException', 'fixture'));
    connectBot($tenant, $admin)->assertStatus(503)->assertJsonPath('detail', $words('unreachable'));
    expect(TelegramBot::query()->count())->toBe(0);

    // Past getMe but refused at the webhook: the row exists, yet nothing looks connected…
    $telegram->failing('getMe', null);
    $telegram->failing('setWebhook', 400);
    connectBot($tenant, $admin)->assertStatus(503)->assertJsonPath('detail', $words('webhook_refused'));
    expect(telegramPage($tenant, $admin, '/admin/telegram/bots')['bots'])->toBe([])
        ->and(TenantKey::query()->where('kind', 'telegram_bot')->whereNull('revoked_at')->count())->toBe(0)
        ->and(telegramTrail())->toBe([]);

    // …and the same press simply works once Telegram agrees.
    $telegram->failing('setWebhook', null);
    connectBot($tenant, $admin)->assertCreated();
    expect(telegramPage($tenant, $admin, '/admin/telegram/bots')['bots'])->toHaveCount(1);
})->with(['en', 'am']);

it('FR-03: re-register rotates the key; when Telegram fails, the working key KEEPS working', function (): void {
    [$tenant, $admin, $telegram] = telegramAdmin();
    connectBot($tenant, $admin)->assertCreated();
    $bot = TelegramBot::query()->sole();
    $first = (string) $bot->key_id;

    foreach ([500, fn () => TelegramTransportError::forMethod('setWebhook', 'ConnectException', 'fixture')] as $failure) {
        $telegram->failing('setWebhook', $failure);
        telegramDoor($tenant, $admin, 'POST', "bots/{$bot->id}/re-register")->assertStatus(503);
        expect($bot->refresh()->key_id)->toBe($first)->and(pressKeyIsLive($first))->toBeTrue('a failed re-register cut off a healthy bot');
    }
    $telegram->failing('setWebhook', 401);
    telegramDoor($tenant, $admin, 'POST', "bots/{$bot->id}/re-register")->assertStatus(422)->assertJsonPath('detail', trans('telegram.error.token_dead'));

    $telegram->failing('setWebhook', null);
    telegramDoor($tenant, $admin, 'POST', "bots/{$bot->id}/re-register")->assertOk()->assertExactJson(['webhook_verified' => true]);
    expect($bot->refresh()->key_id)->not->toBe($first)->and(pressKeyIsLive($first))->toBeFalse()->and(pressKeyIsLive((string) $bot->key_id))->toBeTrue()
        ->and(TenantKey::query()->where('kind', 'telegram_bot')->whereNull('revoked_at')->count())->toBe(1, 'the failed tries must leave no live key behind')
        ->and(array_column(telegramTrail(), 'action_key'))->toBe(['telegram.bot_registered', 'telegram.bot_webhook_reregistered']);
});

it('says so when the webhook is set but Telegram cannot confirm it: connected, not verified', function (): void {
    [$tenant, $admin, $telegram] = telegramAdmin();
    $telegram->failing('getWebhookInfo', 500);

    connectBot($tenant, $admin)->assertCreated()->assertJsonPath('webhook_verified', false);
    expect(TelegramBot::query()->sole()->status)->toBe('active');
});

it('SEC-01: pasting a new token for a connected bot replaces it; another connection method is refused, not switched quietly (FR-06)', function (): void {
    [$tenant, $admin, $telegram] = telegramAdmin();
    connectBot($tenant, $admin, 'direct')->assertCreated();

    connectBot($tenant, $admin, 'direct', ADMIN_BOT_TOKEN_2)->assertCreated();
    $bot = TelegramBot::query()->sole();
    expect($bot->bot_token)->toBe(ADMIN_BOT_TOKEN_2)->and($telegram->webhooks)->toHaveKey(ADMIN_BOT_TOKEN_2);

    connectBot($tenant, $admin, 'business')->assertStatus(422)->assertJsonPath('errors.mode.0', trans('telegram.error.other_mode'));
    expect($bot->refresh()->mode)->toBe('direct')->and($bot->bot_token)->toBe(ADMIN_BOT_TOKEN_2);
});

it('FR-06: the method of a live bot changes at once; leaving the business method asks for the typed word and disconnects nothing', function (): void {
    [$tenant, $admin, $telegram] = telegramAdmin();
    connectBot($tenant, $admin, 'business')->assertCreated();
    $bot = TelegramBot::query()->sole();
    $key = $bot->key_id;
    $lifecycle = app(ConnectionLifecycle::class);
    $lifecycle->applyUpdate($bot->id, supportAccount('conn-ours'));
    $lifecycle->confirm('conn-ours', $admin->identifier());
    $asked = count($telegram->methods);
    $change = fn (string $mode, array $more = []): TestResponse => telegramDoor($tenant, $admin, 'PUT', "bots/{$bot->id}/mode", ['mode' => $mode] + $more);

    foreach (['direct', 'hybrid'] as $mode) {
        $change($mode)->assertStatus(422)->assertJsonPath('errors.confirmed.0', trans('telegram.error.method_confirm'));
        $change($mode, ['confirmed' => false])->assertStatus(422);
    }
    expect($bot->refresh()->mode)->toBe('business');

    $change('hybrid', ['confirmed' => true])->assertOk()->assertExactJson(['mode' => 'hybrid', 'redirect_missing' => false]);
    $change('direct')->assertStatus(422); // from "hybrid" too: this method expects no account at all
    $change('direct', ['confirmed' => true])->assertOk();
    expect($bot->refresh()->mode)->toBe('direct')
        ->and(connectionState('conn-ours'))->toBe('active')
        ->and($bot->key_id)->toBe($key)
        ->and(count($telegram->methods))->toBe($asked, 'a change of the method is ours alone: Telegram is not asked');

    // Towards the accounts nothing is taken away, so no word is asked for.
    $change('hybrid')->assertOk();
    $change('business')->assertOk();
    $change('business')->assertOk(); // a second press is no second line in the log

    $trail = array_values(array_filter(telegramTrail(), static fn (array $row): bool => $row['action_key'] === 'telegram.bot_mode_changed'));
    $steps = array_map(static fn (array $row): array => array_intersect_key((array) json_decode($row['payload'], true), ['mode_before' => 1, 'mode' => 1]), $trail);
    expect(array_map(static fn (array $step): string => $step['mode_before'].' > '.$step['mode'], $steps))->toBe([
        'business > hybrid', 'hybrid > direct', 'direct > hybrid', 'hybrid > business',
    ])->and($trail[0]['actor_id'])->toBe($admin->identifier());
});

it('FR-06/BR-06: a bot without accounts changes without a word; going to "business" says when the message for direct writers is missing', function (): void {
    [$tenant, $admin] = telegramAdmin();
    connectBot($tenant, $admin, 'direct')->assertCreated();
    $bot = TelegramBot::query()->sole();

    telegramDoor($tenant, $admin, 'PUT', "bots/{$bot->id}/mode", ['mode' => 'hybrid'])->assertOk();
    telegramDoor($tenant, $admin, 'PUT', "bots/{$bot->id}/mode", ['mode' => 'business'])->assertOk()->assertJsonPath('redirect_missing', true);

    // The bot handles the next message in the new way: who writes to it directly is sent to the account.
    expect(app(App\Domain\Telegram\ModePolicy::class)->classifyInbound((string) $bot->refresh()->mode, 'direct'))->toBe('redirect');

    telegramDoor($tenant, $admin, 'PUT', "bots/{$bot->id}/mode", ['mode' => 'channel'])->assertStatus(422)->assertJsonPath('errors.mode.0', trans('telegram.error.mode'));
    telegramDoor($tenant, $admin, 'PUT', "bots/{$bot->id}/mode")->assertStatus(422);

    $viewer = User::factory()->create();
    $viewer->forceFill(['role_id' => Role::query()->where('name', 'Agent')->firstOrFail()->identifier(), 'password_set_at' => '2026-01-01T00:00:00Z'])->save();
    app(CapabilityCacheInvalidator::class)->forgetUser($viewer);
    telegramDoor($tenant, $viewer, 'PUT', "bots/{$bot->id}/mode", ['mode' => 'direct'])->assertForbidden();
    expect($bot->refresh()->mode)->toBe('business');
});

it('FR-04: archive asks before it disconnects accounts, then really disconnects them; the bot leaves the list and can come back', function (): void {
    [$tenant, $admin, $telegram] = telegramAdmin();
    connectBot($tenant, $admin, 'business')->assertCreated();
    $bot = TelegramBot::query()->sole();
    $lifecycle = app(ConnectionLifecycle::class);
    $lifecycle->applyUpdate($bot->id, supportAccount('conn-ours'));
    $lifecycle->confirm('conn-ours', $admin->identifier());
    $lifecycle->applyUpdate($bot->id, supportAccount('conn-waiting'));
    expect(telegramPage($tenant, $admin, '/admin/telegram/bots')['bots'][0]['connections'])->toBe(2);

    telegramDoor($tenant, $admin, 'DELETE', "bots/{$bot->id}")->assertStatus(422)->assertJsonPath('detail', trans('telegram.error.live_connections'));
    expect($bot->refresh()->status)->toBe('active')->and($telegram->webhooks)->not->toBeEmpty();

    telegramDoor($tenant, $admin, 'DELETE', "bots/{$bot->id}", ['cascade_acknowledged' => true])->assertOk();
    expect($bot->refresh()->status)->toBe('archived')
        ->and(pressKeyIsLive((string) $bot->key_id))->toBeFalse()
        ->and($telegram->webhooks)->toBe([])
        ->and(connectionState('conn-ours'))->toBe('revoked')
        ->and(connectionState('conn-waiting'))->toBeNull('a never-confirmed account must not stay behind')
        ->and(DB::table('outbox')->where('name', 'telegram.connection.revoked')->count())->toBe(1)
        ->and(telegramPage($tenant, $admin, '/admin/telegram/bots')['bots'])->toBe([]);

    // An archived bot is out of reach of every row action…
    telegramDoor($tenant, $admin, 'POST', "bots/{$bot->id}/re-register")->assertStatus(404);
    telegramDoor($tenant, $admin, 'DELETE', "bots/{$bot->id}")->assertStatus(404);
    telegramDoor($tenant, $admin, 'PUT', "bots/{$bot->id}/mode", ['mode' => 'direct', 'confirmed' => true])->assertStatus(404);
    // …and comes back by connecting it again, with any method.
    connectBot($tenant, $admin, 'direct')->assertCreated();
    expect(TelegramBot::query()->sole()->only(['status', 'mode']))->toBe(['status' => 'active', 'mode' => 'direct']);
});

it('FR-04: a bot whose token was revoked in BotFather can still be archived; an unreachable Telegram changes nothing', function (): void {
    [$tenant, $admin, $telegram] = telegramAdmin();
    connectBot($tenant, $admin)->assertCreated();
    $bot = TelegramBot::query()->sole();

    $telegram->failing('deleteWebhook', fn () => TelegramTransportError::forMethod('deleteWebhook', 'ConnectException', 'fixture'));
    telegramDoor($tenant, $admin, 'DELETE', "bots/{$bot->id}")->assertStatus(503);
    expect($bot->refresh()->status)->toBe('active')->and(pressKeyIsLive((string) $bot->key_id))->toBeTrue();

    $telegram->failing('deleteWebhook', 401);
    telegramDoor($tenant, $admin, 'DELETE', "bots/{$bot->id}")->assertOk();
    expect($bot->refresh()->status)->toBe('archived');
});

it('SEC-04/EC-02: confirm turns a waiting account on, once; the page shows what the admin must compare and the id the door needs', function (): void {
    [$tenant, $admin] = telegramAdmin();
    connectBot($tenant, $admin, 'business')->assertCreated();
    $steps = fn (): array => array_column(telegramPage($tenant, $admin, '/admin/telegram/connections')['checklist'], 'status');
    expect($steps())->toBe(['active', 'pending', 'pending'], 'nothing has happened yet, so nothing may read as done');

    app(ConnectionLifecycle::class)->applyUpdate(TelegramBot::query()->sole()->id, supportAccount('conn-1'));
    $page = telegramPage($tenant, $admin, '/admin/telegram/connections');
    expect($page['pending'])->toMatchArray(['connection_id' => 'conn-1', 'account_name' => 'Fixture Support', 'account_username' => 'fixture_support', 'bot_username' => 'fixture_admin_bot', 'can_reply' => true])
        ->and(array_column($page['checklist'], 'status'))->toBe(['done', 'done', 'active']);

    telegramDoor($tenant, $admin, 'POST', 'connections/conn-1/confirm')->assertOk()->assertExactJson(['confirmed' => true]);
    expect(connectionState('conn-1'))->toBe('active')
        ->and(DB::table('telegram_business_connections')->value('confirmed_by'))->toBe($admin->identifier())
        ->and($steps())->toBe(['done', 'done', 'done']);

    // The second admin: fine, but not a second event or a second audit row.
    telegramDoor($tenant, $admin, 'POST', 'connections/conn-1/confirm')->assertOk();
    expect(DB::table('outbox')->where('name', 'telegram.connection.active')->count())->toBe(1);
    $trail = array_values(array_filter(telegramTrail(), fn (array $row): bool => $row['action_key'] === 'telegram.connection_confirmed'));
    expect($trail)->toHaveCount(1)->and(json_decode($trail[0]['payload'], true))->toMatchArray(['connection_id' => 'conn-1', 'account_user_id' => 700700]);

    // Too late to reject: say so instead of a false "rejected".
    telegramDoor($tenant, $admin, 'POST', 'connections/conn-1/reject')->assertStatus(422)->assertJsonPath('detail', trans('telegram.error.not_waiting'));
    expect(connectionState('conn-1'))->toBe('active');
});

it('EC-01: reject removes the wrong account, keeps its id in the audit trail, and a second press is told it is gone', function (): void {
    [$tenant, $admin] = telegramAdmin();
    connectBot($tenant, $admin, 'business')->assertCreated();
    app(ConnectionLifecycle::class)->applyUpdate(TelegramBot::query()->sole()->id, supportAccount('conn-wrong'));

    telegramDoor($tenant, $admin, 'POST', 'connections/conn-wrong/reject')->assertOk()->assertExactJson(['rejected' => true]);
    expect(connectionState('conn-wrong'))->toBeNull();
    $last = telegramTrail()[1];
    expect($last['action_key'])->toBe('telegram.connection_rejected')
        ->and(json_decode($last['payload'], true))->toMatchArray(['connection_id' => 'conn-wrong', 'account_user_id' => 700700, 'account_username' => 'fixture_support']);
    telegramDoor($tenant, $admin, 'POST', 'connections/conn-wrong/reject')->assertStatus(404);
    telegramDoor($tenant, $admin, 'POST', 'connections/conn-wrong/confirm')->assertStatus(404);
});

it('SEC-04: an account first connected read-only cannot skip the confirm step by turning replies on later', function (): void {
    [$tenant, $admin] = telegramAdmin();
    connectBot($tenant, $admin, 'business')->assertCreated();
    $botId = TelegramBot::query()->sole()->id;
    $lifecycle = app(ConnectionLifecycle::class);

    expect($lifecycle->applyUpdate($botId, supportAccount('conn-ro', canReply: false)))->toBe('paused')
        ->and($lifecycle->applyUpdate($botId, supportAccount('conn-ro')))->toBe('pending', 'nobody confirmed this account');

    $lifecycle->confirm('conn-ro', $admin->identifier());
    expect($lifecycle->applyUpdate($botId, supportAccount('conn-ro', canReply: false)))->toBe('paused')
        ->and($lifecycle->applyUpdate($botId, supportAccount('conn-ro')))->toBe('active', 'a confirmed account resumes by itself');
});

it('C-10: another company\'s bot and account answer 404 and stay untouched', function (): void {
    [$other, $stranger] = telegramAdmin();
    connectBot($other, $stranger, 'business')->assertCreated();
    $foreignBot = TelegramBot::query()->sole()->id;
    app(ConnectionLifecycle::class)->applyUpdate($foreignBot, supportAccount('conn-foreign'));

    [$tenant, $admin] = telegramAdmin();
    foreach ([['POST', "bots/{$foreignBot}/re-register"], ['DELETE', "bots/{$foreignBot}"], ['PUT', "bots/{$foreignBot}/mode", ['mode' => 'direct', 'confirmed' => true]], ['POST', 'connections/conn-foreign/confirm'], ['POST', 'connections/conn-foreign/reject'], ['DELETE', 'bots/not-an-id'], ['DELETE', 'bots/'.Str::uuid7()]] as $door) {
        telegramDoor($tenant, $admin, ...$door)->assertStatus(404);
    }
    expect(telegramTrail())->toBe([]);

    bindTenant($other);
    expect(TelegramBot::query()->sole()->status)->toBe('active')->and(connectionState('conn-foreign'))->toBe('pending');
});

it('keeps the menu row on every request of a long-running Octane worker, not only the first', function (): void {
    [$tenant, $admin] = telegramAdmin();

    foreach (['first', 'second'] as $request) {
        // What Octane itself does before each request it serves.
        (new Laravel\Octane\Listeners\PrepareInertiaForNextOperation)->handle((object) ['sandbox' => app()]);
        expect(telegramPage($tenant, $admin, '/admin/organization')['telegram_nav']['href'] ?? null)->toBe('/admin/telegram/bots', "the {$request} request");
    }
});

it('Doc 03: the menu row and the controls follow the permission — admin, viewer, agent', function (): void {
    [$tenant, $admin] = telegramAdmin(locale: 'am');
    $organization = telegramPage($tenant, $admin, '/admin/organization');
    expect($organization['telegram_nav'])->toBe(['href' => '/admin/telegram/bots', 'label' => trans('telegram.ui.nav', [], 'am')]);
    expect(telegramPage($tenant, $admin, '/admin/telegram/bots')['can'])->toBe(['telegram.bots.view' => true, 'telegram.bots.manage' => true, 'telegram.connections.manage' => true]);

    // A Manager may look at bots, nothing more.
    [$tenant, $manager] = telegramAdmin('Manager');
    $page = telegramPage($tenant, $manager, '/admin/telegram/bots');
    expect($page['telegram_nav']['href'])->toBe('/admin/telegram/bots')->and($page['can'])->toBe(['telegram.bots.view' => true, 'telegram.bots.manage' => false, 'telegram.connections.manage' => false]);
    connectBot($tenant, $manager)->assertStatus(403);
    telegramDoor($tenant, $manager, 'POST', 'connections/any/confirm')->assertStatus(403);
    test()->actingAs($manager, 'staff')->get('https://localhost/admin/telegram/connections')->assertStatus(403);
    bindTenant($tenant);

    // Someone who can open the Backoffice but holds no Telegram key gets no row at all.
    [$tenant, $leader] = telegramAdmin('Team Leader');
    expect(telegramPage($tenant, $leader, '/admin/workflow')['telegram_nav'])->toBeNull();
    test()->actingAs($leader, 'staff')->get('https://localhost/admin/telegram/bots')->assertStatus(403);
});
