<?php

declare(strict_types=1);

use App\Domain\Telegram\Connections\ConnectionLifecycle;
use App\Models\TelegramBot;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| A connection that does not work must be loud (Doc 05 FR-09, SEC-04, FS-04)
|--------------------------------------------------------------------------
|
| The bell for the people who manage bots; the red banner for everyone who
| works in the inbox (owner ruling, 2026-12-29).
*/

/** @return array{0: Tenant, 1: TelegramBot, 2: User, 3: User} tenant, bot, bot manager, agent */
function alertFixture(): array
{
    $tenant = createTenant();
    activateTenant($tenant);
    bindTenant($tenant);
    $bot = TelegramBot::query()->create([
        'telegram_bot_id' => 8_144_038_611, 'username' => 'fixture_alert_bot', 'display_name' => 'Fixture Alert Bot',
        'mode' => 'business', 'bot_token' => '8144038611:FAKECREDalertalertalertalertalertaler',
    ]);
    $manager = grantPermissions(User::factory()->create(), ['telegram.bots.manage', 'telegram.bots.view', 'telegram.connections.manage', 'tickets.view', 'views.manage'], 'Bot Manager');
    $agent = grantPermissions(User::factory()->create(), ['tickets.view'], 'Plain Agent');

    return [$tenant, $bot, $manager, $agent];
}

/** @return array<string, mixed> */
function alertGrant(bool $canReply = true, bool $enabled = true, string $connection = 'conn-alert-1', int $owner = 800950): array
{
    return [
        'id' => $connection,
        'user' => ['id' => $owner, 'is_bot' => false, 'first_name' => 'Fixture Desk', 'username' => 'fixture_desk'],
        'is_enabled' => $enabled, 'can_reply' => $canReply, 'rights' => ['can_reply' => $canReply],
    ];
}

/** Everything the outbox holds reaches the inbox consumer, the way the relay and the worker do it — if it is registered. */
function deliverAlerts(Tenant $tenant): void
{
    foreach (DB::table('outbox')->where('name', 'telegram.connection.notified')->orderBy('id')->get() as $row) {
        $registered = App\Support\Events\ConsumerRegistry::consumersFor('telegram.connection.notified');
        if (in_array(App\Jobs\Inbox\ListProjectorConsumer::class, $registered, true)) {
            $payload = json_decode((string) $row->payload, true);
            app(App\Domain\Inbox\ReadModels\ListProjector::class)->applyEvent((object) [
                'id' => $row->id, 'tenant_id' => $tenant->identifier(), 'name' => $row->name, 'payload' => json_encode($payload),
            ]);
        }
    }
}

/**
 * Ten minutes have passed. The database stamps the time of a state change and the app cannot write
 * it (R-19b), so the test moves the limit instead of the clock; the limit itself is pinned below.
 */
function tenMinutesLater(): void
{
    config(['telegram.pending_alert_minutes' => 0]);
}

function bells(User $user): array
{
    return DB::table('inbox_notifications')->where('user_id', $user->identifier())->orderBy('id')->get()
        ->map(fn (object $r): array => [$r->category, json_decode((string) $r->payload, true)['state'] ?? null])->all();
}

/** @return list<string> the states the inbox banner shows */
function bannerStates(Tenant $tenant, User $user, string $path = '/inbox'): array
{
    $props = test()->actingAs($user, 'staff')->get('https://localhost'.$path)->assertOk()->viewData('page')['props'];
    bindTenant($tenant);

    return array_column($props['connectionAlerts'] ?? [], 'state');
}

/** An account an admin accepted once. */
function acceptedAccount(TelegramBot $bot, User $manager, string $connection = 'conn-alert-1', int $owner = 800950): void
{
    app(ConnectionLifecycle::class)->applyUpdate($bot->id, alertGrant(connection: $connection, owner: $owner));
    app(ConnectionLifecycle::class)->confirm($connection, $manager->identifier());
}

it('FR-09: a paused and a disconnected connection each ring the bell of the people who manage bots — and of nobody else', function (): void {
    [$tenant, $bot, $manager, $agent] = alertFixture();
    $lifecycle = app(ConnectionLifecycle::class);
    $lifecycle->applyUpdate($bot->id, alertGrant());
    $lifecycle->confirm('conn-alert-1', $manager->identifier());

    $lifecycle->applyUpdate($bot->id, alertGrant(canReply: false));
    $lifecycle->applyUpdate($bot->id, alertGrant(enabled: false));
    deliverAlerts($tenant);
    deliverAlerts($tenant); // C-09: the queue may deliver twice

    expect(bells($manager))->toBe([
        ['notify.telegram.connection_state', 'paused'],
        ['notify.telegram.connection_state', 'revoked'],
    ])->and(bells($agent))->toBe([]);
});

it('FS-04: a connection that keeps switching rings once more as "unstable", not every time', function (): void {
    [$tenant, $bot, $manager] = alertFixture();
    $lifecycle = app(ConnectionLifecycle::class);
    $lifecycle->applyUpdate($bot->id, alertGrant());
    $lifecycle->confirm('conn-alert-1', $manager->identifier());

    for ($i = 0; $i < 8; $i++) {
        $lifecycle->applyUpdate($bot->id, alertGrant(canReply: false));
        $lifecycle->applyUpdate($bot->id, alertGrant());
    }
    deliverAlerts($tenant);

    $categories = array_count_values(array_column(bells($manager), 0));
    expect($categories)->toEqual(['notify.telegram.connection_state' => 3, 'notify.telegram.connection_flap_digest' => 1]);
});

it('SEC-04: a connection waiting for confirmation longer than 10 minutes rings once, however often the check runs', function (): void {
    [$tenant, $bot, $manager, $agent] = alertFixture();
    app(ConnectionLifecycle::class)->applyUpdate($bot->id, alertGrant());

    try {
        expect(config('telegram.pending_alert_minutes'))->toBe(10);
        runScheduledCommand('telegram:connection-watch');
        bindTenant($tenant);
        deliverAlerts($tenant);
        expect(bells($manager))->toBe([], 'ten minutes have not passed');

        tenMinutesLater();
        foreach (range(1, 3) as $_) {
            expect(runScheduledCommand('telegram:connection-watch'))->toBe(0);
        }
        bindTenant($tenant);
        deliverAlerts($tenant);

        expect(DB::table('outbox')->where('name', 'telegram.connection.notified')->count())->toBe(1)
            ->and(bells($manager))->toBe([['notify.telegram.connection_pending', 'pending']])
            ->and(bells($agent))->toBe([]);
    } finally {
        cleanupTenants([$tenant->identifier()]);
    }
});

it('SEC-04: a paused connection nobody confirmed gets the 10-minute bell too; a confirmed one does not', function (): void {
    [$tenant, $bot, $manager] = alertFixture();
    $lifecycle = app(ConnectionLifecycle::class);
    $lifecycle->applyUpdate($bot->id, alertGrant(canReply: false));
    $lifecycle->applyUpdate($bot->id, alertGrant(connection: 'conn-alert-2', owner: 800951));
    $lifecycle->confirm('conn-alert-2', $manager->identifier());
    $lifecycle->applyUpdate($bot->id, alertGrant(canReply: false, connection: 'conn-alert-2', owner: 800951));

    tenMinutesLater();
    try {
        runScheduledCommand('telegram:connection-watch');
        bindTenant($tenant);
        deliverAlerts($tenant);

        expect(array_count_values(array_map(fn (array $b): string => (string) $b[1], bells($manager))))
            ->toEqual(['paused' => 1, 'pending' => 1], 'the unknown account rings only as "waiting", the accepted one as "paused"');
    } finally {
        cleanupTenants([$tenant->identifier()]);
    }
});

it('the check runs every minute', function (): void {
    $events = collect(app(Illuminate\Console\Scheduling\Schedule::class)->events())
        ->filter(fn ($e): bool => str_contains((string) $e->command, 'telegram:connection-watch'));

    expect($events)->toHaveCount(1)->and($events->first()->expression)->toBe('* * * * *');
});

it('the red banner shows every connection that does not work, to everyone in the inbox and on the Bots page', function (): void {
    [$tenant, $bot, $manager, $agent] = alertFixture();
    $lifecycle = app(ConnectionLifecycle::class);

    $lifecycle->applyUpdate($bot->id, alertGrant());
    $lifecycle->confirm('conn-alert-1', $manager->identifier());
    expect(bannerStates($tenant, $agent))->toBe([], 'a working connection is quiet');

    $lifecycle->applyUpdate($bot->id, alertGrant(canReply: false));
    expect(bannerStates($tenant, $agent))->toBe(['paused'])
        ->and(bannerStates($tenant, $manager, '/admin/telegram/bots'))->toBe(['paused']);

    $lifecycle->applyUpdate($bot->id, alertGrant(enabled: false));
    expect(bannerStates($tenant, $agent))->toBe(['revoked'])
        ->and(bannerStates($tenant, $manager, '/admin/telegram/bots'))->toBe(['revoked']);
});

it('SEC-04: an account nobody ever accepted is not shown to the staff — only a neutral line on the Bots page, for those who can decide', function (bool $canReply): void {
    [$tenant, $bot, $manager, $agent] = alertFixture();
    $viewer = grantPermissions(User::factory()->create(), ['telegram.bots.view'], 'Bot Viewer');
    // A stranger adds our public bot to his own phone, under a name he chose.
    app(ConnectionLifecycle::class)->applyUpdate($bot->id, alertGrant(canReply: $canReply));
    expect(bannerStates($tenant, $manager, '/admin/telegram/bots'))->toBe([], 'the first ten minutes are normal');
    tenMinutesLater();

    expect(bannerStates($tenant, $agent))->toBe([])
        ->and(bannerStates($tenant, $manager))->toBe([])
        ->and(bannerStates($tenant, $viewer, '/admin/telegram/bots'))->toBe([])
        ->and(bannerStates($tenant, $manager, '/admin/telegram/bots'))->toBe(['unaccepted']);
})->with(['may reply' => [true], 'read only' => [false]]);

it('SEC-04/EC-01: a read-only account nobody accepted can be rejected; an accepted one cannot', function (): void {
    [$tenant, $bot, $manager] = alertFixture();
    acceptedAccount($bot, $manager);
    app(ConnectionLifecycle::class)->applyUpdate($bot->id, alertGrant(canReply: false));
    app(ConnectionLifecycle::class)->applyUpdate($bot->id, alertGrant(canReply: false, connection: 'conn-stranger', owner: 800951));

    $props = test()->actingAs($manager, 'staff')->get('https://localhost/admin/telegram/connections')->assertOk()->viewData('page')['props'];
    bindTenant($tenant);
    expect(array_column($props['connections'], 'can_reject', 'connection_id'))->toEqual(['conn-alert-1' => false, 'conn-stranger' => true]);

    test()->actingAs($manager, 'staff')->postJson('https://localhost/api/staff/admin/telegram/connections/conn-stranger/reject')->assertOk();
    bindTenant($tenant);
    test()->actingAs($manager, 'staff')->postJson('https://localhost/api/staff/admin/telegram/connections/conn-alert-1/reject')->assertStatus(422);
    bindTenant($tenant);
    expect(DB::table('telegram_business_connections')->pluck('connection_id')->all())->toBe(['conn-alert-1'])
        ->and(DB::table('audit_log')->where('action_key', 'telegram.connection_rejected')->count())->toBe(1);
});

it('SEC-04: our own account that comes back and waits stays red, and rings, without the ten minutes', function (bool $canReply, string $state): void {
    [$tenant, $bot, $manager, $agent] = alertFixture();
    acceptedAccount($bot, $manager);
    app(ConnectionLifecycle::class)->applyUpdate($bot->id, alertGrant(enabled: false));
    // Connected again on the phone: a new connection id, and nobody has confirmed it yet.
    app(ConnectionLifecycle::class)->applyUpdate($bot->id, alertGrant(canReply: $canReply, connection: 'conn-alert-new'));

    expect(config('telegram.pending_alert_minutes'))->toBe(10)
        ->and(bannerStates($tenant, $agent))->toBe([$state])
        ->and(bannerStates($tenant, $manager, '/admin/telegram/bots'))->toBe([$state]);
    try {
        runScheduledCommand('telegram:connection-watch');
        runScheduledCommand('telegram:connection-watch');
        bindTenant($tenant);
        deliverAlerts($tenant);
        expect(array_count_values(array_map(static fn (array $b): string => (string) $b[1], bells($manager)))['pending'] ?? 0)->toBe(1);
    } finally {
        cleanupTenants([$tenant->identifier()]);
    }
})->with(['may reply' => [true, 'reconnected'], 'read only' => [false, 'paused_unconfirmed']]);

it('SEC-04: the confirm gate shows our own account first, whoever came later', function (bool $strangerLast): void {
    [, $bot, $manager] = alertFixture();
    acceptedAccount($bot, $manager);
    app(ConnectionLifecycle::class)->applyUpdate($bot->id, alertGrant(enabled: false));
    $waiting = [alertGrant(connection: 'conn-alert-new'), alertGrant(connection: 'conn-stranger', owner: 800951)];
    foreach ($strangerLast ? $waiting : array_reverse($waiting) as $grant) {
        app(ConnectionLifecycle::class)->applyUpdate($bot->id, $grant);
    }

    $props = test()->actingAs($manager, 'staff')->get('https://localhost/admin/telegram/connections')->assertOk()->viewData('page')['props'];
    expect($props['pending']['connection_id'])->toBe('conn-alert-new');
})->with(['the stranger last' => [true], 'the stranger first' => [false]]);

it('FR-09: no bell says "disconnected" or "paused" about an account that was never accepted', function (): void {
    [$tenant, $bot, $manager] = alertFixture();
    $lifecycle = app(ConnectionLifecycle::class);
    $lifecycle->applyUpdate($bot->id, alertGrant());
    $lifecycle->reject('conn-alert-1');
    $lifecycle->applyUpdate($bot->id, alertGrant(enabled: false));
    $lifecycle->applyUpdate($bot->id, alertGrant(canReply: false, connection: 'conn-alert-2', owner: 800951));
    $lifecycle->applyUpdate($bot->id, alertGrant(enabled: false, connection: 'conn-alert-2', owner: 800951));
    deliverAlerts($tenant);

    expect(bells($manager))->toBe([]);
});

it('the banner ends when the same account is connected again, or its bot is archived', function (): void {
    [$tenant, $bot, $manager, $agent] = alertFixture();
    $lifecycle = app(ConnectionLifecycle::class);
    $lifecycle->applyUpdate($bot->id, alertGrant());
    $lifecycle->confirm('conn-alert-1', $manager->identifier());
    $lifecycle->applyUpdate($bot->id, alertGrant(enabled: false));
    expect(bannerStates($tenant, $agent))->toBe(['revoked']);

    // Telegram gives the same account a NEW connection id.
    $lifecycle->applyUpdate($bot->id, alertGrant(connection: 'conn-alert-new'));
    $lifecycle->confirm('conn-alert-new', $manager->identifier());
    expect(bannerStates($tenant, $agent))->toBe([]);

    $lifecycle->applyUpdate($bot->id, alertGrant(enabled: false, connection: 'conn-alert-new'));
    expect(bannerStates($tenant, $agent))->toBe(['revoked']);
    TelegramBot::query()->whereKey($bot->id)->update(['status' => 'archived']);
    expect(bannerStates($tenant, $agent))->toBe([]);
});

it('an account nobody accepted, and that is gone, is nobody\'s problem', function (): void {
    [$tenant, $bot, , $agent] = alertFixture();
    $lifecycle = app(ConnectionLifecycle::class);

    // Rejected by the admin; then its owner removes the bot on the phone (EC-01).
    $lifecycle->applyUpdate($bot->id, alertGrant());
    $lifecycle->reject('conn-alert-1');
    $lifecycle->applyUpdate($bot->id, alertGrant(enabled: false));
    // A stranger who left before anybody looked.
    $lifecycle->applyUpdate($bot->id, alertGrant(connection: 'conn-alert-2', owner: 800951));
    $lifecycle->applyUpdate($bot->id, alertGrant(enabled: false, connection: 'conn-alert-2', owner: 800951));

    expect(bannerStates($tenant, $agent))->toBe([]);
});

it('a new connection that waits is shown even if we never heard that the old one ended', function (): void {
    [$tenant, $bot, $manager, $agent] = alertFixture();
    $lifecycle = app(ConnectionLifecycle::class);
    $lifecycle->applyUpdate($bot->id, alertGrant());
    $lifecycle->confirm('conn-alert-1', $manager->identifier());
    $lifecycle->applyUpdate($bot->id, alertGrant(connection: 'conn-alert-new'));

    expect(bannerStates($tenant, $agent))->toBe(['reconnected']);
});

it('an account that moved to another bot of the company is not "disconnected"', function (): void {
    [$tenant, $bot, $manager, $agent] = alertFixture();
    $second = TelegramBot::query()->create([
        'telegram_bot_id' => 8_144_038_612, 'username' => 'fixture_alert_two_bot', 'display_name' => 'Fixture Alert Two',
        'mode' => 'business', 'bot_token' => '8144038612:FAKECREDalertalertalertalertalertaler',
    ]);
    $lifecycle = app(ConnectionLifecycle::class);
    $lifecycle->applyUpdate($bot->id, alertGrant());
    $lifecycle->confirm('conn-alert-1', $manager->identifier());
    $lifecycle->applyUpdate($second->id, alertGrant(connection: 'conn-alert-2'));
    $lifecycle->confirm('conn-alert-2', $manager->identifier());
    $lifecycle->applyUpdate($bot->id, alertGrant(enabled: false));

    expect(bannerStates($tenant, $agent))->toBe([]);
});

it('SEC-04: an account that was disconnected and comes back under its old id rings when it waits', function (): void {
    [$tenant, $bot, $manager] = alertFixture();
    $lifecycle = app(ConnectionLifecycle::class);
    $lifecycle->applyUpdate($bot->id, alertGrant());
    $lifecycle->confirm('conn-alert-1', $manager->identifier());
    $lifecycle->applyUpdate($bot->id, alertGrant(enabled: false));
    $lifecycle->applyUpdate($bot->id, alertGrant());

    tenMinutesLater();
    try {
        runScheduledCommand('telegram:connection-watch');
        bindTenant($tenant);
        deliverAlerts($tenant);
        expect(bells($manager))->toContain(['notify.telegram.connection_pending', 'pending']);
    } finally {
        cleanupTenants([$tenant->identifier()]);
    }
});

it('an open inbox of somebody who is not online, or may only read, learns it too', function (): void {
    [$tenant, $bot, $manager, $agent] = alertFixture();
    acceptedAccount($bot, $manager);
    app(ConnectionLifecycle::class)->applyUpdate($bot->id, alertGrant(canReply: false));

    $status = test()->actingAs($agent, 'staff')->getJson('https://localhost/inbox/status')->assertOk();
    bindTenant($tenant);

    expect($status->json('connection_alerts.0.state'))->toBe('paused')
        ->and($status->json('status'))->toBe('offline');
});

it('C-08: the banner names the account and speaks the language of the reader', function (): void {
    [$tenant, $bot, $manager, $agent] = alertFixture();
    acceptedAccount($bot, $manager);
    app(ConnectionLifecycle::class)->applyUpdate($bot->id, alertGrant(canReply: false));
    $agent->forceFill(['locale' => 'am'])->save();

    $props = test()->actingAs($agent, 'staff')->get('https://localhost/inbox')->assertOk()->viewData('page')['props'];
    $words = ['account' => 'Fixture Desk', 'bot' => 'fixture_alert_bot'];

    expect($props['connectionAlerts'][0]['text'])->toBe((string) __('telegram.alerts.paused', $words, 'am'))
        ->and($props['connectionAlerts'][0]['text'])->toContain('Fixture Desk')
        ->and($props['connectionAlerts'][0]['text'])->not->toBe((string) __('telegram.alerts.paused', $words, 'en'));
});

it('an inbox that is already open learns it from its half-minute signal, and the bell row carries the account name', function (): void {
    [$tenant, $bot, $manager] = alertFixture();
    acceptedAccount($bot, $manager);
    app(ConnectionLifecycle::class)->applyUpdate($bot->id, alertGrant(canReply: false));
    deliverAlerts($tenant);

    $beat = test()->actingAs($manager, 'staff')->postJson('https://localhost/inbox/status/heartbeat')->assertOk();
    bindTenant($tenant);
    $rows = test()->actingAs($manager, 'staff')->getJson('https://localhost/inbox/notifications')->assertOk();
    bindTenant($tenant);

    expect($beat->json('connection_alerts.0.state'))->toBe('paused')
        ->and($rows->json('notifications.0.account_name'))->toBe('Fixture Desk');
});
