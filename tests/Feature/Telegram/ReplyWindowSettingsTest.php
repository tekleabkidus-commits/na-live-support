<?php

declare(strict_types=1);

use App\Domain\Conversations\Adapters\DeliveryFailureReason;
use App\Domain\Rbac\RoleSeeder;
use App\Domain\Rbac\RoleTemplates;
use App\Domain\Telegram\Api\TelegramApiError;
use App\Domain\Telegram\ErrorClassifier;
use App\Domain\Telegram\Window\WindowObservations;
use App\Domain\Telegram\Window\WindowSweep;
use App\Domain\Telegram\Window\WindowTracker;
use App\Jobs\Telegram\WindowCalibrationConsumer;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Rbac\CapabilityCacheInvalidator;
use App\Support\Settings\SettingsRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
|--------------------------------------------------------------------------
| Doc 05 FR-21/FR-22, BR-05, EC-14 — the reply-window page saves, and Telegram's own limit wins
|--------------------------------------------------------------------------
*/

const WINDOW_KEY = 'telegram.business.window_hours';

/** @return array{tenant: Tenant, admin: User, bot: string} */
function windowScene(string $mode = 'business', string $role = RoleTemplates::SUPER_ADMIN): array
{
    $tenant = createTenant();
    app(RoleSeeder::class)->seed();
    $admin = User::factory()->create(['name' => 'Fixture Admin']);
    $admin->forceFill(['role_id' => Role::query()->where('name', $role)->firstOrFail()->identifier(), 'password_set_at' => '2026-01-01T00:00:00Z'])->save();
    app(CapabilityCacheInvalidator::class)->forgetUser($admin);
    activateTenant($tenant);
    bindTenant($tenant);
    $bot = (string) Str::uuid7();
    DB::table('telegram_bots')->insert([
        'id' => $bot, 'tenant_id' => $tenant->identifier(), 'telegram_bot_id' => random_int(1_000_000_000, 9_999_999_999),
        'username' => 'fixture_window_bot', 'display_name' => 'Fixture Window Bot', 'mode' => $mode,
    ]);

    return ['tenant' => $tenant, 'admin' => $admin, 'bot' => $bot];
}

/** @param array{tenant: Tenant, admin: User, bot: string} $s */
function windowAccount(array $s, string $connection, int $account, string $state = 'active'): void
{
    DB::table('telegram_business_connections')->insert([
        'id' => (string) Str::uuid7(), 'tenant_id' => $s['tenant']->identifier(), 'bot_id' => $s['bot'], 'connection_id' => $connection,
        'account_user_id' => $account, 'account_name' => 'Fixture '.$account, 'account_username' => 'fixture_'.$account, 'user_chat_id' => $account, 'state' => $state, 'can_reply' => true,
    ]);
}

/**
 * A chat on one account with a customer message, its window open.
 *
 * @param  array{tenant: Tenant, admin: User, bot: string}  $s
 * @return array{conversation: string, inbound: string}
 */
function windowChat(array $s, string $connection): array
{
    $customer = App\Models\Customer::query()->create(['display_name' => 'Fixture Player', 'username' => '@fixture_'.Str::random(8), 'is_shell' => true, 'created_source' => 'staff']);
    $conversation = (string) Str::uuid7();
    DB::table('conversations')->insert([
        'id' => $conversation, 'tenant_id' => $s['tenant']->identifier(), 'channel' => 'telegram', 'channel_ref_id' => $s['bot'],
        'business_connection_id' => $connection, 'external_chat_id' => 'chat-'.Str::random(8), 'customer_id' => $customer->identifier(), 'state' => 'active',
    ]);
    $inbound = windowCustomerWrites($s, $conversation);

    return ['conversation' => $conversation, 'inbound' => $inbound];
}

/** @param array{tenant: Tenant, admin: User, bot: string} $s */
function windowCustomerWrites(array $s, string $conversation): string
{
    $id = (string) Str::uuid7();
    DB::table('messages')->insert([
        'id' => $id, 'tenant_id' => $s['tenant']->identifier(), 'conversation_id' => $conversation, 'direction' => 'in', 'author_type' => 'customer',
        'author_id' => (string) DB::table('conversations')->where('id', $conversation)->value('customer_id'), 'kind' => 'text', 'body' => 'hi', 'external_message_id' => 'ext-'.Str::random(8), 'channel_meta' => '{}',
    ]);
    app(WindowTracker::class)->openFromInbound($conversation, $id);

    return $id;
}

/** Hours from the customer's message to the end of the window. */
function windowLength(string $conversation, string $inbound): float
{
    return round((float) DB::selectOne('SELECT extract(epoch FROM (c.reply_window_expires_at - m.created_at)) / 3600 AS h FROM conversations c, messages m WHERE c.id = ? AND m.id = ?', [$conversation, $inbound])->h, 3);
}

/**
 * A reply that Telegram refused `$after` after the customer wrote, and its event through the real consumer.
 *
 * @param  array{tenant: Tenant, admin: User, bot: string}  $s
 * @param  array{conversation: string, inbound: string}  $chat
 * @param  array<string, mixed>  $error
 */
function windowRefusal(array $s, array $chat, string $after, string $reason = 'window_expired', array $error = []): string
{
    $id = (string) Str::uuid7();
    $failedAt = DB::selectOne('SELECT (created_at + ?::interval)::text AS at FROM messages WHERE id = ?', [$after, $chat['inbound']])->at;
    DB::table('messages')->insert([
        'id' => $id, 'tenant_id' => $s['tenant']->identifier(), 'conversation_id' => $chat['conversation'], 'direction' => 'out', 'author_type' => 'agent',
        'author_id' => $s['admin']->identifier(), 'kind' => 'text', 'body' => 'a reply', 'delivery_state' => 'failed_final',
        'delivery_error' => json_encode(['reason' => $reason, 'attempts' => 1, 'failed_final_at' => $failedAt] + $error), 'channel_meta' => '{}',
    ]);
    windowEvent($s, $chat['conversation'], $id, $reason);

    return $id;
}

/** @param array{tenant: Tenant, admin: User, bot: string} $s */
function windowEvent(array $s, string $conversation, string $message, string $reason): void
{
    $event = (string) Str::uuid7();
    DB::table('events')->insert([
        'id' => $event, 'tenant_id' => $s['tenant']->identifier(), 'name' => 'message.failed',
        'payload' => json_encode(['tenant_id' => $s['tenant']->identifier(), 'message_id' => $message, 'conversation_id' => $conversation, 'reason' => $reason]),
    ]);
    (new WindowCalibrationConsumer($event))->handle(app(App\Domain\Telegram\Window\WindowCalibration::class));
    bindTenant($s['tenant']);
}

/** @param array{tenant: Tenant, admin: User, bot: string} $s */
function windowSave(array $s, string $method, string $key, array $body = []): TestResponse
{
    $response = test()->actingAs($s['admin'], 'staff')->json($method, 'https://localhost/api/staff/settings/'.$key, $body);
    bindTenant($s['tenant']);

    return $response;
}

/** @param array{tenant: Tenant, admin: User, bot: string} $s */
function windowPage(array $s): array
{
    $props = test()->actingAs($s['admin'], 'staff')->get('https://localhost/admin/telegram/reply-window')->assertOk()->viewData('page')['props'];
    bindTenant($s['tenant']);

    // The values are rows of the settings engine (Doc 16 FR-08): here by what they decide.
    $rows = array_column($props['rows'], null, 'key');

    return $props + ['hours' => $rows[WINDOW_KEY], 'notify' => $rows['telegram.window.closing_notify'], 'closing' => $rows['telegram.window.closing_hours']];
}

it('FR-21: the number saved on the page is the window of the customer\'s next message, with who changed it, and it goes back', function (): void {
    $s = windowScene();
    windowAccount($s, 'conn-1', 501);
    $page = windowPage($s);
    expect($page['hours'])->toMatchArray(['value' => 24, 'version' => null, 'modified' => false])
        ->and($page['may'])->toBeTrue()->and($page['closing'])->toMatchArray(['value' => 2, 'editable' => false])->and($page['mostHours'])->toBeNull()->and($page['record'])->toBe([]);

    windowSave($s, 'PUT', WINDOW_KEY, ['value' => 20, 'version' => $page['hours']['version']])->assertOk();
    $chat = windowChat($s, 'conn-1');
    expect(windowLength($chat['conversation'], $chat['inbound']))->toBe(20.0);

    $page = windowPage($s);
    expect($page['hours'])->toMatchArray(['value' => 20, 'version' => 1, 'modified' => true])->and($page['hours']['provenance'])->toContain('Fixture Admin')
        ->and(json_decode((string) DB::table('audit_log')->where('action_key', 'tenant.setting_changed')->value('payload'), true))
        ->toMatchArray(['key' => WINDOW_KEY, 'old_value' => 24, 'new_value' => 20]);

    windowSave($s, 'DELETE', WINDOW_KEY)->assertOk();
    expect(windowPage($s)['hours'])->toMatchArray(['value' => 24, 'modified' => false]);
});

it('FR-21/FR-22: 0, 25 and "a lot" are refused, a stale page loses to a colleague, and the closing threshold belongs to nobody', function (): void {
    $s = windowScene();
    foreach ([0, 25, 'a lot', null, 2.5] as $value) {
        windowSave($s, 'PUT', WINDOW_KEY, ['value' => $value])->assertStatus(422);
    }
    windowSave($s, 'PUT', WINDOW_KEY, ['value' => 20])->assertOk();
    windowSave($s, 'PUT', WINDOW_KEY, ['value' => 18, 'version' => 1])->assertOk();
    windowSave($s, 'PUT', WINDOW_KEY, ['value' => 12, 'version' => 1])->assertStatus(409);
    windowSave($s, 'PUT', 'telegram.window.closing_hours', ['value' => 5])->assertForbidden();
    expect(app(SettingsRepository::class)->get(WINDOW_KEY))->toBe(18);
});

it('Doc 03: a person who manages bots and may not change settings reads the page and saves nothing', function (): void {
    $s = windowScene();
    DB::table('user_permission_overrides')->insert([
        'id' => (string) Str::uuid7(), 'tenant_id' => $s['tenant']->identifier(), 'user_id' => $s['admin']->identifier(),
        'permission' => 'settings.edit', 'effect' => 'deny', 'reason' => 'fixture', 'granted_by' => $s['admin']->identifier(),
    ]);
    app(CapabilityCacheInvalidator::class)->forgetUser($s['admin']);
    expect(windowPage($s)['may'])->toBeFalse();
    windowSave($s, 'PUT', WINDOW_KEY, ['value' => 20])->assertForbidden();
});

it('FR-21/EC-14: a reply that Telegram refused before our own end closes the chat, is written down, and shortens the window of that account alone', function (): void {
    $s = windowScene();
    windowAccount($s, 'conn-1', 501);
    windowAccount($s, 'conn-2', 502);
    $chat = windowChat($s, 'conn-1');
    $refused = windowRefusal($s, $chat, '20 hours 8 minutes');

    $row = DB::table('conversations')->where('id', $chat['conversation'])->first(['reply_window_state']);
    expect($row->reply_window_state)->toBe('expired')
        ->and(DB::table('outbox')->where('name', 'telegram.window.expired')->count())->toBe(1, 'the inbox and the SLA clock must hear it');

    windowEvent($s, $chat['conversation'], $refused, 'window_expired');   // C-09: the same event again
    expect(DB::table('telegram_window_observations')->count())->toBe(1)
        ->and(DB::table('outbox')->where('name', 'telegram.window.expired')->count())->toBe(1);

    $page = windowPage($s);
    expect($page['record'])->toHaveCount(1)
        ->and($page['record'][0])->toMatchArray(['account' => '@fixture_501', 'configured_hours' => 24, 'observed_seconds' => 72_480, 'limits' => true])
        ->and($page['mostHours'])->toBeNull('the other account has no limit, so 24 still means something');

    $again = windowCustomerWrites($s, $chat['conversation']);
    expect(windowLength($chat['conversation'], $again))->toBe(20.133);
    // The account keeps its limit after a reconnect, which gives it a new connection id.
    windowAccount($s, 'conn-1-new', 501);
    $new = windowChat($s, 'conn-1-new');
    expect(windowLength($new['conversation'], $new['inbound']))->toBe(20.133);
    $other = windowChat($s, 'conn-2');
    expect(windowLength($other['conversation'], $other['inbound']))->toBe(24.0);
    // BR-05: an operator may go below it, never above.
    app(SettingsRepository::class)->set(WINDOW_KEY, 6);
    $short = windowChat($s, 'conn-1');
    expect(windowLength($short['conversation'], $short['inbound']))->toBe(6.0);
});

it('BR-05: when every connected account has a learned limit, no larger number is taken, by saving or by resetting', function (): void {
    $s = windowScene();
    windowAccount($s, 'conn-1', 501);
    windowRefusal($s, windowChat($s, 'conn-1'), '20 hours 8 minutes');
    expect(windowPage($s)['mostHours'])->toBe(20);

    windowSave($s, 'PUT', WINDOW_KEY, ['value' => 21])->assertStatus(422)->assertJsonPath('errors.value.0', __('telegram.error.window_learned', ['hours' => 20]));
    windowSave($s, 'PUT', WINDOW_KEY, ['value' => 20])->assertOk();
    windowSave($s, 'DELETE', WINDOW_KEY)->assertStatus(422);
    expect(app(SettingsRepository::class)->get(WINDOW_KEY))->toBe(20);
});

it('FR-21: nothing is learned from another reason, from a reason we worked out ourselves, from a refusal after our own end, or below one hour', function (): void {
    $s = windowScene();
    windowAccount($s, 'conn-1', 501);
    $chat = windowChat($s, 'conn-1');
    windowRefusal($s, $chat, '3 hours', 'invalid_content');
    windowRefusal($s, $chat, '3 hours', 'window_expired', ['foreseen' => true]);
    windowRefusal($s, $chat, '25 hours');
    expect(DB::table('telegram_window_observations')->count())->toBe(0)
        ->and(DB::table('conversations')->where('id', $chat['conversation'])->value('reply_window_state'))->toBe('open');

    windowRefusal($s, $chat, '10 minutes');
    expect(DB::table('conversations')->where('id', $chat['conversation'])->value('reply_window_state'))->toBe('expired')
        ->and(windowPage($s)['record'][0]['limits'])->toBeFalse()
        ->and(windowPage($s)['mostHours'])->toBeNull();
    $next = windowCustomerWrites($s, $chat['conversation']);
    expect(windowLength($chat['conversation'], $next))->toBe(24.0);
});

it('FR-24: a customer who wrote again after the refusal keeps the new window', function (): void {
    $s = windowScene();
    windowAccount($s, 'conn-1', 501);
    $chat = windowChat($s, 'conn-1');
    $refused = (string) Str::uuid7();
    // The refusal lies between the two messages of the customer.
    DB::statement('SELECT pg_sleep(0.02)');
    $between = DB::selectOne('SELECT clock_timestamp()::text AS at')->at;
    DB::statement('SELECT pg_sleep(0.02)');
    windowCustomerWrites($s, $chat['conversation']);
    DB::table('messages')->insert([
        'id' => $refused, 'tenant_id' => $s['tenant']->identifier(), 'conversation_id' => $chat['conversation'], 'direction' => 'out', 'author_type' => 'agent',
        'author_id' => $s['admin']->identifier(), 'kind' => 'text', 'body' => 'a reply', 'delivery_state' => 'failed_final',
        'delivery_error' => json_encode(['reason' => 'window_expired', 'failed_final_at' => $between]), 'channel_meta' => '{}',
    ]);
    windowEvent($s, $chat['conversation'], $refused, 'window_expired');

    expect(DB::table('telegram_window_observations')->count())->toBe(1)
        ->and(DB::table('conversations')->where('id', $chat['conversation'])->value('reply_window_state'))->toBe('open');
});

it('FR-18: Telegram\'s own word for a closed window is window_expired; a wait that we refuse ourselves says so (EC-08)', function (): void {
    $refusal = ErrorClassifier::classify(TelegramApiError::fromResponse('sendMessage', 400, ['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: BUSINESS_PEER_USAGE_MISSING']));
    expect($refusal->reason)->toBe(DeliveryFailureReason::WindowExpired)->and($refusal->foreseen)->toBeFalse();
    $wait = ErrorClassifier::classify(TelegramApiError::fromResponse('sendMessage', 429, ['ok' => false, 'error_code' => 429, 'description' => 'Too Many Requests', 'parameters' => ['retry_after' => 300]]), remainingWindowSeconds: 200);
    expect($wait->reason)->toBe(DeliveryFailureReason::WindowExpired)->and($wait->foreseen)->toBeTrue();
});

it('FR-22: the sweep warns from the registered threshold, and the switch for the bell is saved (what it does: ListProjectorTest)', function (): void {
    $s = windowScene();
    windowAccount($s, 'conn-1', 501);
    $chat = windowChat($s, 'conn-1');
    DB::statement("UPDATE conversations SET reply_window_expires_at = clock_timestamp() + interval '3 hours' WHERE id = ?", [$chat['conversation']]);
    app(WindowTracker::class)->index($chat['conversation'], (string) DB::table('conversations')->where('id', $chat['conversation'])->value('reply_window_expires_at'));
    $now = (int) DB::selectOne('SELECT (extract(epoch from clock_timestamp()) * 1000000)::bigint AS m')->m;
    expect(app(WindowSweep::class)->run($now)['closing'])->toBe(0, 'three hours left is not two');
    app(SettingsRepository::class)->set('telegram.window.closing_hours', 4, tenantSurface: false);
    expect(app(WindowSweep::class)->run($now)['closing'])->toBe(1);

    $page = windowPage($s);
    expect($page['notify']['value'])->toBeTrue();
    windowSave($s, 'PUT', 'telegram.window.closing_notify', ['value' => false, 'version' => null])->assertOk();
    expect(windowPage($s)['notify']['value'])->toBeFalse();
});

it('FR-30: the simulator lists open windows by ticket and never by name, ends the chosen one, and is empty on production', function (): void {
    $s = windowScene();
    windowAccount($s, 'conn-1', 501);
    $chat = windowChat($s, 'conn-1');
    $page = windowPage($s);
    expect($page['staging'])->toBeTrue()->and(array_column($page['windows'], 'id'))->toBe([$chat['conversation']])
        ->and(json_encode($page['windows']))->not->toContain('Fixture Player');

    test()->actingAs($s['admin'], 'staff')->postJson('https://localhost/admin/telegram/tools/simulate-window-expiry', ['conversation_id' => $chat['conversation']])->assertOk();
    bindTenant($s['tenant']);
    expect(DB::table('conversations')->where('id', $chat['conversation'])->value('reply_window_state'))->toBe('expired')
        ->and(windowPage($s)['windows'])->toBe([]);

    windowCustomerWrites($s, $chat['conversation']);
    app()->detectEnvironment(fn (): string => 'production');
    try {
        $page = windowPage($s);
    } finally {
        app()->detectEnvironment(fn (): string => 'testing');
    }
    expect($page['staging'])->toBeFalse()->and($page['windows'])->toBe([]);
});

it('N-01: what one company has learned is invisible to another', function (): void {
    $s = windowScene();
    windowAccount($s, 'conn-1', 501);
    windowRefusal($s, windowChat($s, 'conn-1'), '20 hours');
    windowScene();
    expect(app(WindowObservations::class)->latest())->toBe([])->and(app(WindowObservations::class)->mostHours())->toBeNull();
});
