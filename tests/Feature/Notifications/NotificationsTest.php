<?php

declare(strict_types=1);

use App\Domain\Notifications\Choices;
use App\Domain\Notifications\Families;
use App\Domain\Notifications\NotificationGate;
use App\Domain\Notifications\Recipients;
use App\Jobs\Notifications\AskAgain;
use App\Jobs\Notifications\NotifyConsumer;
use App\Jobs\Notifications\SendNotice;
use App\Mail\WrittenMail;
use App\Models\User;
use App\Support\Settings\SettingsRepository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__.'/../Settings/SettingsSupport.php';

/* Doc 16 FR-09, T-05, EC-04, EC-05, EC-12, BR-06; H-08 to H-16. */

function noticeTell(User $to, string $category = 'notify.inbox.assignment', array $facts = [], ?string $ticket = null, ?string $event = null): string
{
    $event ??= (string) Str::uuid7();
    app(NotificationGate::class)->tell($category, $to->identifier(), $event, $facts, $ticket);
    noticeWork();

    return $event;
}

/** @return list<string> categories in the bell of this person */
function noticeBell(User $of): array
{
    return DB::table('inbox_notifications')->where('user_id', $of->identifier())->whereRaw("NOT jsonb_exists(payload, 'quiet')")->orderBy('id')->pluck('category')->all();
}

/** @return list<string> "email:sent" for each thing that left the app */
function noticeSent(User $to): array
{
    return DB::table('notification_deliveries')->where('user_id', $to->identifier())->orderBy('id')->get()->map(static fn (object $r): string => $r->channel.':'.$r->state.($r->reason === null ? '' : ':'.$r->reason))->all();
}

/** The queue does what waits. */
function noticeWork(): void
{
    foreach (DB::table('notification_deliveries')->where('state', 'waiting')->orderBy('id')->pluck('id') as $id) {
        app()->call([new SendNotice((string) $id), 'handle']);
    }
}

/** @param array<string, mixed> $payload */
function noticeEvent(string $name, array $payload): void
{
    foreach (app(Recipients::class)->of($name, $payload + ['tenant_id' => $GLOBALS['__settings_tenant']->identifier()]) as $notice) {
        app(NotificationGate::class)->tell($notice['category'], $notice['user'], (string) Str::uuid7(), $notice['facts'], $notice['ticket']);
    }
}

/** One open ticket of this company. */
function ticketFixtureIn(App\Models\Tenant $tenant): string
{
    bindTenant($tenant);
    $customer = App\Models\Customer::query()->create(['display_name' => 'Fixture Player', 'username' => '@n_'.Str::random(6), 'is_shell' => true, 'created_source' => 'staff']);
    [$chat, $ticket] = [(string) Str::uuid7(), (string) Str::uuid7()];
    DB::table('conversations')->insert(['id' => $chat, 'tenant_id' => $tenant->identifier(), 'channel' => 'fakechan', 'channel_ref_id' => 'bot-1', 'external_chat_id' => 'chat-'.Str::random(10), 'customer_id' => $customer->identifier(), 'state' => 'active']);
    DB::table('tickets')->insert(['id' => $ticket, 'tenant_id' => $tenant->identifier(), 'conversation_id' => $chat, 'customer_id' => $customer->identifier(), 'number' => random_int(1, 2_000_000_000), 'status' => 'open', 'priority' => 'normal', 'source' => 'agent']);

    return $ticket;
}

/** The SMS part is on, has a connection and the template for the team. */
function noticeSmsOn(): void
{
    Laravel\Pennant\Feature::activate('sms.enabled');
    app(SettingsRepository::class)->set('sms.events.security_notification.enabled', true);
    app(App\Domain\Sms\Templates\TemplateSeeder::class)->seed('00000000-0000-7000-8000-0000000000aa');
    app(App\Domain\Sms\Gateways\FixtureGatewaySeeder::class)->seed('00000000-0000-7000-8000-0000000000aa');
}

it('writes one row and one mail for an event, however often it comes', function (): void {
    Mail::fake();
    [, $admin] = settingsScene();
    settingsApi($admin, 'PUT', '/notifications/mine', ['family' => 'assignment', 'channel' => 'email', 'on' => true])->assertOk()->assertJsonPath('mine.rows.0.cells.email.by', 'own');
    $event = noticeTell($admin);
    noticeTell($admin, event: $event);
    expect(noticeBell($admin))->toBe(['notify.inbox.assignment'])->and(noticeSent($admin))->toBe(['email:sent']);
    Mail::assertQueuedCount(1);
    app()->call([new SendNotice((string) DB::table('notification_deliveries')->value('id')), 'handle']);
    Mail::assertQueuedCount(1);
});

it('speaks to a person in their language and says nothing about a customer', function (): void {
    Mail::fake();
    [$tenant, $admin] = settingsScene();
    DB::table('users')->where('id', $admin->identifier())->update(['locale' => 'am']);
    $ticket = ticketFixtureIn($tenant);
    settingsApi($admin, 'PUT', '/notifications/mine', ['family' => 'assignment', 'channel' => 'email', 'on' => true])->assertOk();
    noticeTell($admin, ticket: $ticket);
    Mail::assertQueued(WrittenMail::class, static function (WrittenMail $mail) use ($admin, $ticket): bool {
        expect($mail->hasTo($admin->getAttribute('email')))->toBeTrue()->and((string) $mail->email?->text)->toContain('ተመድቧል')->toContain('/inbox/t/'.$ticket)->and($mail->email?->subject)->toContain('#');

        return true;
    });
});

it('keeps a mention for its view when the bell does not want it', function (): void {
    [, $admin] = settingsScene();
    foreach (['mention', 'assignment'] as $family) {
        settingsApi($admin, 'PUT', '/notifications/mine', ['family' => $family, 'channel' => 'in_app', 'on' => false])->assertOk();
    }
    noticeTell($admin, 'notify.inbox.mention');
    noticeTell($admin);
    expect(noticeBell($admin))->toBe([])->and(DB::table('inbox_notifications')->pluck('category')->all())->toBe(['notify.inbox.mention']);
});

it('lands in the app when the choices cannot be read', function (): void {
    Mail::fake();
    [, $admin] = settingsScene();
    $broken = false;
    DB::connection()->beforeExecuting(static function (string $query) use (&$broken): void {
        if ($broken && str_contains($query, 'notification_user_prefs')) {
            throw new RuntimeException('the table is away');
        }
    });
    settingsApi($admin, 'PUT', '/notifications/mine', ['family' => 'assignment', 'channel' => 'in_app', 'on' => false])->assertOk();
    settingsApi($admin, 'PUT', '/notifications/mine', ['family' => 'assignment', 'channel' => 'email', 'on' => true])->assertOk();
    Queue::fake();
    $broken = true;
    noticeTell($admin);
    expect(noticeBell($admin))->toBe(['notify.inbox.assignment'])->and(noticeSent($admin))->toBe([]);

    // FS-05: the email and the SMS wait until the choices can be read again; the bell does not ring twice.
    $again = Queue::pushed(AskAgain::class);
    expect($again)->toHaveCount(1)->and(fn (): mixed => app()->call([$again->first(), 'handle']))->toThrow(Exception::class);
    $broken = false;
    app()->call([$again->first(), 'handle']);
    app()->call([$again->first(), 'handle']);
    noticeWork();
    expect(noticeBell($admin))->toBe(['notify.inbox.assignment'])
        ->and(noticeSent($admin))->toBe(['email:sent']);
});

it('stops after twenty mails in an hour and leaves the rest in the bell', function (): void {
    Mail::fake();
    [, $admin] = settingsScene();
    settingsApi($admin, 'PUT', '/notifications/mine', ['family' => 'assignment', 'channel' => 'email', 'on' => true])->assertOk();
    foreach (range(1, 22) as $ignored) {
        noticeTell($admin);
    }
    Mail::assertQueuedCount(20);
    expect(count(noticeBell($admin)))->toBe(22)->and(array_count_values(noticeSent($admin)))->toBe(['email:sent' => 20, 'email:skipped:too_many' => 2]);
});

it('changes the default of a role, tells how many it reaches, and leaves who chose for themselves', function (): void {
    [, $admin] = settingsScene();
    $role = (string) $admin->getAttribute('role_id');
    $colleague = User::factory()->create(['role_id' => $role]);
    DB::table('users')->where('id', $colleague->identifier())->update(['role_id' => $role]);
    app(Choices::class)->choose($colleague->identifier(), 'follower', 'email', false);

    $answer = settingsApi($admin, 'PUT', "/notifications/roles/{$role}", ['family' => 'follower', 'channel' => 'email', 'on' => true])->assertOk()->json('shown');
    $row = collect($answer['rows'])->firstWhere('family', 'follower');
    expect($answer['role']['people'])->toBe(2)->and($row['cells']['email'])->toMatchArray(['platform' => false, 'role' => true, 'chose' => 1])
        ->and(app(Choices::class)->now($admin->identifier(), 'follower')['email'])->toMatchArray(['on' => true, 'by' => 'role'])
        ->and(app(Choices::class)->now($colleague->identifier(), 'follower')['email'])->toMatchArray(['on' => false, 'by' => 'own'])
        ->and(auditPayloads('notification.role_default_changed')[0])->toMatchArray(['family' => 'follower', 'channel' => 'email', 'old_value' => null, 'new_value' => true]);
    // The same again is no change and leaves no entry.
    settingsApi($admin, 'PUT', "/notifications/roles/{$role}", ['family' => 'follower', 'channel' => 'email', 'on' => true])->assertOk();
    expect(auditPayloads('notification.role_default_changed'))->toHaveCount(1);
});

it('a locked kind cannot be muted, says who and why, and needs a reason', function (): void {
    [, $admin] = settingsScene();
    $role = (string) $admin->getAttribute('role_id');
    $lock = static fn (array $with): Illuminate\Testing\TestResponse => settingsApi($admin, 'POST', "/notifications/roles/{$role}/mandate", $with + ['family' => 'sla', 'channel' => 'in_app', 'mandated' => true]);
    $lock(['reason' => ' '])->assertStatus(422)->assertJsonPath('refusal_code', 'reason');
    $lock(['reason' => 'A missed reply time nobody saw coming cannot be explained.'])->assertOk();

    settingsApi($admin, 'PUT', '/notifications/mine', ['family' => 'sla', 'channel' => 'in_app', 'on' => false])->assertStatus(409)->assertJsonPath('refusal_code', 'mandated');
    $mine = settingsPage($admin, '/notifications')->assertOk()->viewData('page')['props']['mine'];
    $row = collect($mine['rows'])->firstWhere('family', 'sla');
    expect($row['lock']['reason'])->toContain('cannot be explained')->and($row['lock']['by'])->toContain((string) $admin->getAttribute('name'))->and($row['cells']['in_app']['by'])->toBe('mandate')->and($mine['keep'])->toBe(1);
    // A choice from before the lock is still there and comes back with it.
    $lock(['mandated' => false, 'reason' => null])->assertOk();
    expect(app(Choices::class)->now($admin->identifier(), 'sla')['in_app']['by'])->toBe('platform')->and(array_column(auditPayloads('notification.mandate_changed'), 'mandated'))->toBe([true, false]);
});

it('a lock waits for a second person when the company wants two', function (): void {
    settingsScene();
    $rights = ['settings.view', 'settings.edit', 'admin.roles.manage', 'admin.overrides.manage'];
    [$first, $second] = [settingsPerson($rights, 'First Admin'), settingsPerson($rights, 'Second Admin')];
    app(SettingsRepository::class)->set('rbac.four_eyes', true);
    $role = (string) $first->getAttribute('role_id');
    settingsApi($first, 'POST', "/notifications/roles/{$role}/mandate", ['family' => 'channel', 'channel' => 'email', 'mandated' => true, 'reason' => 'Every hour counts.'])->assertStatus(202)->assertJsonPath('waits', true);
    expect(app(Choices::class)->role($role))->toBe([]);
    $id = (string) DB::table('pending_changes')->value('id');
    settingsApi($second, 'POST', "/changes/{$id}", ['decision' => 'approved'])->assertOk();
    expect(app(Choices::class)->role($role)['channel']['email'])->toMatchArray(['mandated' => true, 'by' => $first->getAttribute('name')])
        ->and(noticeBell($second))->toBe(['notify.workspace.approval']);
});

it('sends an SMS only with a number and a consent, through the one door, and says nothing in it', function (): void {
    [, $admin] = settingsScene();
    $sms = static fn (): ?string => app(Choices::class)->smsProblem(app(Choices::class)->profile($admin->identifier()));
    expect($sms())->toBe('module');
    noticeSmsOn();
    expect($sms())->toBe('phone');
    settingsApi($admin, 'PUT', '/notifications/mine', ['family' => 'assignment', 'channel' => 'sms', 'on' => true])->assertStatus(409)->assertJsonPath('refusal_code', 'closed');
    settingsApi($admin, 'PUT', '/notifications/phone', ['phone' => '0911234567', 'consent' => true])->assertStatus(422)->assertJsonPath('refusal_code', 'phone');
    settingsApi($admin, 'PUT', '/notifications/phone', ['phone' => '+251 911 234 567', 'consent' => false])->assertStatus(422)->assertJsonPath('refusal_code', 'consent');
    $shown = settingsApi($admin, 'PUT', '/notifications/phone', ['phone' => '+251 911 234 567', 'consent' => true])->assertOk()->json('mine.phone');
    expect($shown)->not->toContain('911234')->and((string) DB::table('notification_profiles')->value('phone'))->not->toContain('911')
        ->and(auditPayloads('notification.sms_consent_changed')[0])->toMatchArray(['consent' => true, 'number_ends_with' => '67']);

    settingsApi($admin, 'PUT', '/notifications/mine', ['family' => 'assignment', 'channel' => 'sms', 'on' => true])->assertOk();
    noticeTell($admin);
    $row = DB::table('sms_messages')->first();
    expect($row?->phone)->toBe('+251911234567')->and($row?->event)->toBe('security_notification')->and($row?->ticket_id)->toBeNull()->and(noticeSent($admin))->toBe(['sms:sent']);

    settingsApi($admin, 'PUT', '/notifications/phone', ['phone' => null, 'consent' => false])->assertOk()->assertJsonPath('mine.phone', null);
    noticeTell($admin);
    expect(DB::table('sms_messages')->count())->toBe(1)->and(auditPayloads('notification.sms_consent_changed'))->toHaveCount(2);
});

it('mutes for a while, until midnight where the person is', function (): void {
    Mail::fake();
    [, $admin] = settingsScene();
    settingsApi($admin, 'PUT', '/notifications/mine', ['family' => 'assignment', 'channel' => 'email', 'on' => true])->assertOk();
    settingsApi($admin, 'PUT', '/notifications/zone', ['zone' => 'Mars/Olympus'])->assertStatus(422);
    $zone = (string) DB::table('ref_timezones')->where('code', '<>', app(Choices::class)->zone($admin->identifier()))->whereNull('deprecated_at')->value('code');
    settingsApi($admin, 'PUT', '/notifications/zone', ['zone' => $zone])->assertOk();
    $until = settingsApi($admin, 'POST', '/notifications/mute', ['for' => 'today'])->assertOk()->json('until');
    expect(Carbon\CarbonImmutable::parse($until)->setTimezone($zone)->format('H:i'))->toBe('23:59');
    noticeTell($admin);
    expect(noticeBell($admin))->toHaveCount(1);
    Mail::assertNothingQueued();
    settingsApi($admin, 'POST', '/notifications/mute', ['for' => null])->assertOk()->assertJsonPath('until', null);
    noticeTell($admin);
    Mail::assertQueuedCount(1);
    settingsApi($admin, 'POST', '/notifications/mute', ['for' => 'forever'])->assertStatus(422);
});

it('asks once more at the moment of sending', function (): void {
    Mail::fake();
    [, $admin] = settingsScene();
    settingsApi($admin, 'PUT', '/notifications/mine', ['family' => 'assignment', 'channel' => 'email', 'on' => true])->assertOk();
    app(NotificationGate::class)->tell('notify.inbox.assignment', $admin->identifier(), (string) Str::uuid7());
    expect(noticeSent($admin))->toBe(['email:waiting']);
    settingsApi($admin, 'PUT', '/notifications/mine', ['family' => 'assignment', 'channel' => 'email', 'on' => false])->assertOk();
    noticeWork();
    expect(noticeSent($admin))->toBe(['email:skipped:not_wanted']);
    Mail::assertNothingQueued();
});

it('tells the right people about each event nobody else delivers', function (): void {
    Mail::fake();
    [$tenant, $admin] = settingsScene(['settings.view', 'settings.edit', 'branding.edit', 'sms.gateways.manage', 'automation.rules.edit', 'reports.supervisor.live', 'tickets.view']);
    $agent = settingsPerson(['tickets.view'], 'Agent Role');
    $ticket = ticketFixtureIn($tenant);
    DB::table('tickets')->where('id', $ticket)->update(['assignee_id' => $agent->identifier()]);
    $queue = DB::table('queues')->first(['id']) ?? null;

    noticeEvent('sla.warned', ['ticket_id' => $ticket, 'stage' => 'first_response']);
    expect(noticeBell($agent))->toBe(['notify.inbox.sla_warning'])->and(noticeBell($admin))->toBe([]);
    noticeEvent('sla.breached', ['ticket_id' => $ticket, 'stage' => 'first_response']);
    expect(noticeBell($agent))->toHaveCount(2)->and(noticeBell($admin))->toBe(['notify.inbox.sla_warning']); // the supervisor hears of a missed one

    noticeEvent('ticket.reopened', ['ticket_id' => $ticket, 'assignee_id' => $agent->identifier()]);
    noticeEvent('ticket.follower_added', ['ticket_id' => $ticket, 'user_id' => $agent->identifier(), 'by' => $agent->identifier()]); // their own doing: no news
    noticeEvent('ticket.escalation_rerouted', ['ticket_id' => $ticket, 'notify_user_id' => $agent->identifier()]);
    noticeEvent('automation.notify.requested', ['ticket_id' => $ticket, 'category' => 'notify.invented', 'rule_id' => (string) Str::uuid7(), 'user_ids' => [$agent->identifier(), (string) Str::uuid7()]]);
    expect(array_slice(noticeBell($agent), 2))->toBe(['notify.inbox.reopened', 'notify.inbox.escalation', 'notify.automation.rule']);

    DB::table('inbox_notifications')->where('user_id', $admin->identifier())->update(['read_at' => now()]);
    $before = count(noticeBell($admin));
    noticeEvent('rescue.flagged', ['ticket_id' => $ticket, 'reason' => 'heartbeat_lost']);
    noticeEvent('sms.gateway.health_changed', ['gateway_id' => (string) Str::uuid7(), 'new_health' => 'down']);
    noticeEvent('sms.cost.threshold', ['spend' => '120', 'threshold' => '100', 'currency' => 'ETB']);
    noticeEvent('sms.broadcast.completed', ['actor_id' => $admin->identifier(), 'sent' => 9, 'failed' => 1]);
    noticeEvent('automation.webhook.disabled', ['rule_id' => '']);
    noticeEvent('branding.sender_state_changed', ['domain' => 'mail.selam.example', 'new_state' => 'verified']); // good news nobody waits for
    noticeEvent('branding.sender_state_changed', ['domain' => 'mail.selam.example', 'new_state' => 'lapsed']);
    noticeEvent('tenant.quota_threshold_reached', ['quota' => 'storage_gb', 'threshold_percent' => 80]);
    noticeEvent('tenant.quota_threshold_reached', ['quota' => 'storage_gb', 'threshold_percent' => 80]); // once a day
    noticeEvent('tenant.quota_exceeded', ['quota' => 'ai_tokens_per_day']);
    expect(array_slice(noticeBell($admin), $before))->toBe([
        'notify.routing.rescue_flagged', 'notify.sms.gateway_health', 'notify.sms.cost_threshold', 'notify.sms.broadcast_finished', 'notify.automation.problem', 'notify.workspace.sender', 'notify.workspace.quota', 'notify.ai.quota_80',
    ])->and(noticeBell($agent))->toHaveCount(5);
});

it('H-09 to H-13: a ticket that comes back, skills nobody has, a stopped rule or broadcast reach who can act', function (): void {
    Mail::fake();
    [$tenant, $supervisor] = settingsScene(['automation.rules.edit', 'reports.supervisor.live', 'tickets.view']);
    $agent = settingsPerson(['tickets.view'], 'Agent Role');
    $ticket = ticketFixtureIn($tenant);
    [$department, $queue] = [(string) Str::uuid7(), (string) Str::uuid7()];
    DB::table('departments')->insert(['id' => $department, 'tenant_id' => $tenant->identifier(), 'name' => json_encode(['en' => 'Payments']), 'slug' => 'payments']);
    DB::table('queues')->insert(['id' => $queue, 'tenant_id' => $tenant->identifier(), 'department_id' => $department, 'name' => 'Deposits']);
    DB::table('tickets')->where('id', $ticket)->update(['assignee_id' => $agent->identifier(), 'department_id' => $department]);

    noticeEvent('rescue.auto_returned', ['ticket_id' => $ticket]);
    noticeEvent('routing.no_skill_match', ['queue_id' => $queue, 'waiting_count' => 4]);
    noticeEvent('automation.loop_guard.tripped', ['rule_id' => (string) Str::uuid7()]);
    noticeEvent('sms.broadcast.canceled', ['actor_id' => $supervisor->identifier(), 'sent' => 3, 'failed' => 0]);
    noticeEvent('ticket.deescalated', ['ticket_id' => $ticket, 'actor_id' => $supervisor->identifier()]);
    noticeEvent('ticket.deescalated', ['ticket_id' => $ticket, 'actor_id' => $agent->identifier()]); // their own doing: no news
    expect(noticeBell($supervisor))->toBe(['notify.routing.rescue_flagged', 'notify.routing.no_skill_match', 'notify.automation.problem', 'notify.sms.broadcast_finished'])
        ->and(noticeBell($agent))->toBe(['notify.inbox.escalation']);
});

it('has a sentence for every category in both languages, and none of them shows a key', function (): void {
    [$tenant] = settingsScene();
    $ticket = ticketFixtureIn($tenant);
    $words = app(App\Domain\Notifications\NoticeWords::class);
    $kinds = ['notify.inbox.sla_warning' => ['soon', 'missed'], 'notify.inbox.follower' => ['status', 'reply', 'escalation', 'added'], 'notify.inbox.escalation' => ['back', 'rerouted'], 'notify.sms.gateway_health' => ['down', 'degraded', 'healthy'],
        'notify.routing.rescue_flagged' => ['heartbeat_lost', 'channel_unreachable', 'returned'], 'notify.automation.problem' => ['guard', 'webhook'], 'notify.workspace.quota' => ['full'], 'notify.sms.broadcast_finished' => ['stopped']];
    foreach (App\Support\Notifications\NotificationCategories::keys() as $category) {
        foreach (['', ...($kinds[$category] ?? [])] as $kind) {
            foreach (['en', 'am'] as $language) {
                $said = $words->of($category, ['kind' => $kind, 'quota' => 'storage_gb'], $ticket, $language);
                expect($said['title'])->not->toBe('')->not->toBe(__('notifications.say.other', [], $language), "{$category} {$kind}")->not->toContain('notifications.say')->not->toMatch('/:[a-z]/');
            }
        }
    }
});

it('is a page for everybody, and the roles are not', function (): void {
    settingsScene();
    $agent = settingsPerson(['tickets.view'], 'Agent Role');
    $page = settingsPage($agent, '/notifications')->assertOk()->viewData('page');
    expect(array_column($page['props']['menu'], 'group'))->toBe(['notifications'])->and(array_column($page['props']['mine']['rows'], 'family'))->toContain('assignment')->not->toContain('channel')->and($page['props']['mine']['hidden'])->toBeGreaterThan(3);
    settingsPage($agent, '/notifications/roles')->assertForbidden();
    settingsApi($agent, 'PUT', '/notifications/mine', ['family' => 'invented', 'channel' => 'email', 'on' => true])->assertStatus(422);
});

it('shows what a supervisor wrote to a queue in the bell', function (): void {
    [, $admin] = settingsScene(['tickets.view']);
    $event = (string) Str::uuid7();
    $job = new NotifyConsumer($event);
    app()->call([$job, 'handle']); // an event that is gone is nothing to do
    noticeTell($admin, 'notify.routing.broadcast', ['note' => 'Please take the oldest first.', 'person_id' => $admin->identifier()]);
    $row = test()->actingAs($admin, 'staff')->getJson('https://localhost/inbox/notifications')->json('notifications.0');
    expect($row['more'])->toBe('Please take the oldest first.')->and($row['said'])->toContain((string) $admin->getAttribute('name'));
});

it('gives every category a row, and no row two names', function (): void {
    $families = Families::all();
    foreach (require base_path('registries/notifications.php') as $category) {
        $family = Families::of($category['category_key']);
        expect($families)->toHaveKey($family)
            ->and(array_diff($category['default_channels'], $families[$family]['on']))->toBe([], $category['category_key']);
    }
});

it('tells who can repair a bot, once a day, that it is silent or set up wrongly', function (): void {
    [$tenant, $admin] = settingsScene(['telegram.bots.manage']);
    [$bot, $other] = [(string) Str::uuid7(), (string) Str::uuid7()];
    foreach ([$bot, $bot, $other] as $id) {
        app(App\Domain\Telegram\ModePolicy::class)->flagUnconfiguredSource($id, 'connection');
    }
    expect(noticeBell($admin))->toBe(['notify.telegram.misconfigured_source', 'notify.telegram.misconfigured_source']);
});

it('tells the admins once when a quota is used up, though the work that hit it was refused', function (): void {
    $tenant = createTenant(['quota_overrides' => ['quota.ai_tokens_per_day' => 10]]);
    activateTenant($tenant);
    bindTenant($tenant);
    Queue::fake();
    foreach ([1, 2, 3] as $ignored) {
        expect(fn (): mixed => app(App\Support\Quota\QuotaMeter::class)->allow(App\Support\Quota\Quota::AiTokensPerDay, 11, App\Support\Quota\QuotaSurface::Staff))->toThrow(App\Support\Quota\QuotaExceeded::class);
    }
    $told = Queue::pushed(App\Jobs\Notifications\TellQuota::class);
    expect($told)->toHaveCount(1);
    app()->call([$told->first(), 'handle']);
    expect(waitingEvents('tenant.quota_exceeded'))->toEqualCanonicalizing([['quota' => 'ai_tokens_per_day', 'tenant_id' => $tenant->identifier()]]);
});

it('texts a colleague about each thing that happened, also when two happen within ten minutes', function (): void {
    [, $admin] = settingsScene();
    Laravel\Pennant\Feature::activate('sms.enabled');
    app(SettingsRepository::class)->set('sms.events.security_notification.enabled', true);
    app(App\Domain\Sms\Templates\TemplateSeeder::class)->seed((string) Str::uuid7());
    app(App\Domain\Sms\Gateways\FixtureGatewaySeeder::class)->seed((string) Str::uuid7());
    settingsApi($admin, 'PUT', '/notifications/phone', ['phone' => '+251 911 234 567', 'consent' => true])->assertOk();
    settingsApi($admin, 'PUT', '/notifications/mine', ['family' => 'escalation', 'channel' => 'sms', 'on' => true])->assertOk();
    $gate = app(NotificationGate::class);
    [$one, $two] = [(string) Str::uuid7(), (string) Str::uuid7()];
    foreach ([$one, $two, $two] as $event) { // the second one is delivered twice
        $gate->tell('notify.inbox.escalation', $admin->identifier(), $event);
    }
    foreach (DB::table('notification_deliveries')->where('channel', 'sms')->where('state', 'waiting')->orderBy('id')->pluck('id') as $id) {
        app()->call([new SendNotice((string) $id), 'handle']);
    }
    expect(DB::table('sms_messages')->where('state', 'skipped')->count())->toBe(0)->and(DB::table('sms_messages')->count())->toBe(2)
        ->and(DB::table('notification_deliveries')->where('channel', 'sms')->pluck('state')->all())->toBe(['sent', 'sent']);
});
