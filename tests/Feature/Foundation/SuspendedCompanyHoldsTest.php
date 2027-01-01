<?php

declare(strict_types=1);

use App\Domain\Ai\KillSwitch\KillSwitches;
use App\Domain\Automation\Webhooks\WebhookDeliveries;
use App\Domain\Automation\Webhooks\WebhookDestinations;
use App\Domain\Conversations\Adapters\AdapterRegistry;
use App\Domain\Conversations\Adapters\Capabilities;
use App\Domain\Conversations\Adapters\ReplyWindow;
use App\Domain\Conversations\Outbound\ComposeOutbound;
use App\Domain\Conversations\Outbound\LaneWorker;
use App\Domain\Conversations\Storage\ConversationRepository;
use App\Domain\Foundation\Tenancy\TenantLifecycle;
use App\Domain\Foundation\Tenancy\TenantState;
use App\Domain\Sms\Catalog\SendableEvent;
use App\Domain\Sms\Pipeline\EnqueueSms;
use App\Domain\Sms\Pipeline\SendRequest;
use App\Jobs\Auth\SessionInvalidationConsumer;
use App\Jobs\Automation\WebhookDeliveryJob;
use App\Models\Customer;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Auth\Sessions\SessionRegistry;
use App\Support\Auth\Sessions\TenantPrefixedSessionHandler;
use App\Support\Settings\SettingsRepository;
use App\Support\Tenancy\RlsSession;
use App\Support\Tenancy\TenantContext;
use App\Support\Timers\DueSet;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\Support\Adapters\FakeChannelAdapter;

require_once __DIR__.'/../Sms/PipelineSupport.php';

/*
|--------------------------------------------------------------------------
| Doc 01 FR-05/US-02 — a suspended company sends nothing on any way out, keeps what waits, and
| sends it when it is active again. What comes IN is InboundPipelineTest's (BR-05) and
| SuspendedTenantMatrixTest's (AC-08).
|--------------------------------------------------------------------------
*/

/** Suspend and come back to the same bound company. */
function holdCompany(Tenant $tenant): void
{
    suspendTenant($tenant);
    bindTenant($tenant);
}

function resumeCompany(Tenant $tenant): void
{
    activateTenant($tenant);
    bindTenant($tenant);
}

it('leaves a reply in its lane, whatever the channel, and sends it after the reactivation', function (): void {
    $tenant = activateTenant(createTenant());
    bindTenant($tenant);
    $adapter = new FakeChannelAdapter(new Capabilities(
        maxText: 4096, mediaTypes: [], supportsTyping: false, supportsEdit: false, supportsDelete: false, supportsButtons: false, replyWindow: ReplyWindow::none(),
    ));
    app(AdapterRegistry::class)->register('fakechan', $adapter, 'webchat-in', 'webchat-out');
    $customer = Customer::query()->create(['display_name' => 'Fixture', 'username' => '@fixture_hold', 'is_shell' => true, 'created_source' => 'staff']);
    $conversation = app(ConversationRepository::class)->findOrCreateForInbound('fakechan', 'bot-1', 'chat-hold', $customer->identifier());
    $compose = function (string $author, string $body) use ($conversation, $tenant): Message {
        $message = app(ComposeOutbound::class)->compose($conversation, $author, null, 'text', $body);
        bindTenant($tenant);

        return $message;
    };

    $before = $compose('agent', 'written before the suspension');
    holdCompany($tenant);
    $during = $compose('system', 'written by a rule during it');

    expect(app(LaneWorker::class)->processOnce(CarbonImmutable::now('UTC')))->toBe(0)
        ->and($adapter->sent)->toBe([])
        ->and($before->refresh()->delivery_state)->toBe('queued')
        ->and($during->refresh()->delivery_state)->toBe('queued');

    resumeCompany($tenant);
    app(LaneWorker::class)->processOnce(CarbonImmutable::now('UTC'));
    app(LaneWorker::class)->processOnce(CarbonImmutable::now('UTC'));
    expect($before->refresh()->delivery_state)->toBe('sent')->and($during->refresh()->delivery_state)->toBe('sent');
});

it('stops in the middle of a round when the company is suspended while it sends', function (): void {
    $tenant = activateTenant(createTenant());
    bindTenant($tenant);
    $adapter = new FakeChannelAdapter(new Capabilities(
        maxText: 4096, mediaTypes: [], supportsTyping: false, supportsEdit: false, supportsDelete: false, supportsButtons: false, replyWindow: ReplyWindow::none(),
    ));
    app(AdapterRegistry::class)->register('fakechan', $adapter, 'webchat-in', 'webchat-out');
    foreach (['one', 'two', 'three'] as $chat) {
        $customer = Customer::query()->create(['display_name' => 'Fixture', 'username' => '@fixture_'.$chat, 'is_shell' => true, 'created_source' => 'staff']);
        app(ComposeOutbound::class)->compose(app(ConversationRepository::class)->findOrCreateForInbound('fakechan', 'bot-1', 'chat-'.$chat, $customer->identifier()), 'agent', null, 'text', $chat);
        bindTenant($tenant);
    }

    $asked = 0;
    app(LaneWorker::class)->processOnce(CarbonImmutable::now('UTC'), function () use (&$asked, $tenant): bool {
        if (++$asked === 2) {
            holdCompany($tenant);
        }

        return true;
    });

    expect(DB::table('messages')->where('delivery_state', 'sent')->count())->toBe(1);
});

it('holds an SMS that is asked for, one that is already on its way, and even the answer to STOP; all go out afterwards', function (): void {
    $scene = smsPipeScene();
    $tenant = $scene['tenant'];
    Queue::fake();
    app(SettingsRepository::class)->set('sms.quiet_hours', ['start' => '00:00', 'end' => '00:00']);
    $ask = fn (SendableEvent $event): string => (string) DB::transaction(fn () => app(EnqueueSms::class)->enqueue(
        new SendRequest($event, $scene['ticket']->customer_id, $scene['ticket']->identifier()),
    ))->smsMessageId;
    $state = fn (string $id): string => (string) DB::table('sms_messages')->where('id', $id)->value('state');

    $onItsWay = $ask(SendableEvent::TicketResolved);
    $stop = (string) Str::uuid7();
    DB::table('sms_messages')->insert([
        'id' => $stop, 'tenant_id' => $tenant->identifier(), 'event' => 'optout_confirmation', 'language' => 'en', 'phone' => $scene['phone'],
        'state' => 'queued', 'guard_log' => '[]', 'lane' => 'sms-transactional', 'rendered_body' => 'You will get no more messages.',
    ]);
    expect($state($onItsWay))->toBe('queued');

    holdCompany($tenant);
    $asked = $ask(SendableEvent::TicketCreated);
    smsPipeRunJob($onItsWay);
    smsPipeRunJob($stop);
    expect([$state($asked), $state($onItsWay), $state($stop)])->toBe(['held', 'held', 'held']);

    $later = (int) ((microtime(true) + 3600) * 1_000_000);
    Artisan::call('sms:release-held', ['--now' => $later]);
    bindTenant($tenant);
    expect([$state($asked), $state($onItsWay), $state($stop)])->toBe(['held', 'held', 'held'])
        // Contained, not counted: the candidate list is one for all companies, and other tests leave theirs in it.
        ->and(app(DueSet::class)->due('sms_hold_release', $later * 2))->toContain(...array_map(
            static fn (string $id): string => DueSet::member($tenant->identifier(), $id), [$asked, $onItsWay, $stop],
        ));

    resumeCompany($tenant);
    Artisan::call('sms:release-held', ['--now' => $later + 7_200_000_000]);
    bindTenant($tenant);
    expect([$state($asked), $state($onItsWay), $state($stop)])->toBe(['queued', 'queued', 'queued']);
    smsPipeRunJob($stop);
    expect($state($stop))->toBe('sent');
});

it('keeps an automation webhook waiting without using one of its tries', function (): void {
    [$tenant] = ticketFixture('open');
    activateTenant($tenant);
    bindTenant($tenant);
    Queue::fake();
    Http::fake(['*' => Http::response('', 200)]);
    app(SettingsRepository::class)->set('tenant.outbound_webhook_secret', 'fixture-secret-0001');
    $destination = app(WebhookDestinations::class)->create('CRM', 'https://hooks.example.test/live', grantAllPermissions(ticketActor([], 'Fixture Hooks'))->identifier())['id'];
    $delivery = app(WebhookDeliveries::class)->enqueue($destination, null, null, 'ticket.created', ['ticket' => ['id' => 'x']]);

    holdCompany($tenant);
    (new WebhookDeliveryJob($delivery))->handle(app(WebhookDeliveries::class));
    Http::assertNothingSent();
    Queue::assertPushed(WebhookDeliveryJob::class, static fn (WebhookDeliveryJob $job): bool => $job->delay === WebhookDeliveryJob::LOOK_AGAIN_SECONDS);
    $row = DB::table('automation_webhook_deliveries')->where('id', $delivery)->first();
    expect($row->state)->toBe('queued')->and((int) $row->attempts)->toBe(0);

    resumeCompany($tenant);
    (new WebhookDeliveryJob($delivery))->handle(app(WebhookDeliveries::class));
    expect(DB::table('automation_webhook_deliveries')->where('id', $delivery)->value('state'))->toBe('delivered');
});

it('stops looking at what waits once the company is archived, and sends none of it', function (): void {
    $scene = smsPipeScene();
    $tenant = $scene['tenant'];
    Queue::fake();
    Http::fake(['*' => Http::response('', 200)]);
    app(SettingsRepository::class)->set('sms.quiet_hours', ['start' => '00:00', 'end' => '00:00']);
    $destination = app(WebhookDestinations::class)->create('CRM', 'https://hooks.example.test/live', grantAllPermissions(ticketActor([], 'Fixture Hooks'))->identifier())['id'];
    $delivery = app(WebhookDeliveries::class)->enqueue($destination, null, null, 'ticket.created', ['ticket' => ['id' => 'x']]);
    holdCompany($tenant);
    $sms = (string) DB::transaction(fn () => app(EnqueueSms::class)->enqueue(
        new SendRequest(SendableEvent::TicketCreated, $scene['ticket']->customer_id, $scene['ticket']->identifier()),
    ))->smsMessageId;
    app(TenantLifecycle::class)->transition(Tenant::query()->findOrFail($tenant->identifier()), TenantState::Archived, AuditActor::System, reason: 'test fixture');
    bindTenant($tenant);

    Queue::fake();
    (new WebhookDeliveryJob($delivery))->handle(app(WebhookDeliveries::class));
    Queue::assertNothingPushed();

    $later = (int) ((microtime(true) + 3600) * 1_000_000);
    Artisan::call('sms:release-held', ['--now' => $later]);
    bindTenant($tenant);
    expect(DB::table('sms_messages')->where('id', $sms)->value('state'))->toBe('held')
        ->and(app(DueSet::class)->due('sms_hold_release', $later * 2))->not->toContain(DueSet::member($tenant->identifier(), $sms));
    Http::assertNothingSent();
});

it('switches every AI surface off, and back on', function (): void {
    $tenant = activateTenant(createTenant());
    bindTenant($tenant);
    $off = fn (): array => array_map(static fn (string $surface): bool => app(KillSwitches::class)->isOff($surface, 'telegram', 'bot-a'), KillSwitches::SURFACES);

    expect($off())->toBe([false, false, false]);
    holdCompany($tenant);
    expect($off())->toBe([true, true, true]);
    resumeCompany($tenant);
    expect($off())->toBe([false, false, false]);
});

/** A signed-in person of an active company, with one live session in the index. */
function holdSignedIn(): array
{
    $tenant = activateTenant(createTenant());
    $user = asTenant($tenant, fn (): User => grantPermissions(User::factory()->create(), ['tickets.view', 'conversations.view'], 'Fixture Hold Role'));
    Redis::connection(config()->string('session.connection'))->command('setex', [TenantPrefixedSessionHandler::keyFor($tenant->identifier(), 'fixture-open-page'), 3600, 'x']);
    app(SessionRegistry::class)->register($tenant->identifier(), $user->identifier(), 'fixture-open-page', CarbonImmutable::now());
    app(TenantContext::class)->clear();
    app(RlsSession::class)->clear();

    return [$tenant, $user];
}

it('signs everybody out when the company is suspended, and nobody when it is active again before the work runs', function (): void {
    [$tenant, $user] = holdSignedIn();
    $live = fn (): array => app(SessionRegistry::class)->liveSessionsFor($tenant->identifier(), $user->identifier());
    $consume = fn (string $event) => asTenant($tenant, fn () => app()->call([new SessionInvalidationConsumer($event), 'handle']));
    $event = fn (): string => asTenant($tenant, fn (): string => (string) DB::table('events')->where('name', 'tenant.state_changed')->orderByDesc('id')->value('id'));
    expect(App\Support\Events\ConsumerRegistry::consumersFor('tenant.state_changed'))->toBe([SessionInvalidationConsumer::class]);

    suspendTenant($tenant);
    $suspended = $event();
    activateTenant($tenant);
    $consume($suspended);
    expect($live())->toBe(['fixture-open-page']);

    suspendTenant($tenant);
    $consume($event());
    expect($live())->toBe([]);
    expect(asTenant($tenant, fn (): int => DB::table('audit_log')->where('action_key', 'auth.session.revoked')->count()))->toBe(1);
});

it('takes an open page to the sign-in card with the banner, ends its session and its "remember me"', function (): void {
    [$tenant, $user] = holdSignedIn();
    suspendTenant($tenant);
    app(TenantContext::class)->clear();
    app(RlsSession::class)->clear();
    $remember = auth('staff')->getRecallerName();

    test()->actingAs($user, 'staff')->get('https://localhost/inbox')
        ->assertRedirect('https://localhost/login')
        ->assertCookieExpired($remember);
    expect(auth('staff')->hasUser())->toBeFalse();

    $page = test()->get('https://localhost/login')->assertOk()->viewData('page')['props'];
    expect($page['standing']['closed'])->toBe(__('foundation.tenant.banner.suspended'));

    // A stranger's sign-in page says nothing about any company (Doc 02 SEC-01).
    test()->flushSession();
    expect(test()->get('https://localhost/login')->viewData('page')['props']['standing']['closed'])->toBeNull();
});

it('refuses the right password at the sign-in form, in words that name nobody\'s fault, until the company is active again', function (): void {
    $tenant = activateTenant(createTenant());
    $email = 'held-'.Str::lower(Str::random(8)).'@fixture.example';
    asTenant($tenant, fn () => User::factory()->create(['email' => $email, 'password' => 'the-correct-password', 'password_set_at' => '2026-01-01T00:00:00Z']));
    $signIn = function () use ($email) {
        auth('staff')->forgetUser();
        test()->flushSession();
        app(TenantContext::class)->clear();
        app(RlsSession::class)->clear();

        return test()->withServerVariables(['REMOTE_ADDR' => isolatedAuthIp()])->postJson('https://localhost/login', ['email' => $email, 'password' => 'the-correct-password']);
    };

    suspendTenant($tenant);
    expect($signIn()->assertClientError()->getContent())->toContain(__('auth.failed.suspended_tenant'));
    expect(auth('staff')->check())->toBeFalse();

    activateTenant($tenant);
    $signIn()->assertOk();
});

it('stores what a customer writes to the bot of a suspended company, from the door to the row', function (): void {
    [$tenant, $key, $keyId] = webhookFixture('telegram_bot', ['header_secret_hash' => hash('sha256', 'fixture-secret')]);
    asTenant($tenant, fn () => App\Models\TelegramBot::query()->create([
        'telegram_bot_id' => 8_144_038_608, 'username' => 'fixture_suspended_bot', 'display_name' => 'Fixture', 'mode' => 'direct', 'key_id' => $keyId,
    ]));
    suspendTenant($tenant);
    app(TenantContext::class)->clear();
    app(RlsSession::class)->clear();

    test()->withHeaders(['Authorization' => 'Bearer '.$key, 'X-Telegram-Bot-Api-Secret-Token' => 'fixture-secret'])
        ->postJson('https://localhost/api/webhooks/telegram', ['update_id' => 1, 'message' => [
            'message_id' => 10, 'date' => 1_790_000_000, 'text' => 'Where is my money?',
            'chat' => ['id' => 777_002, 'type' => 'private'], 'from' => ['id' => 777_002, 'is_bot' => false, 'first_name' => 'Fixture'],
        ]])->assertStatus(202);

    expect(asTenant($tenant, fn (): array => DB::table('messages')->where('direction', 'in')->pluck('body')->all()))->toBe(['Where is my money?']);
});
