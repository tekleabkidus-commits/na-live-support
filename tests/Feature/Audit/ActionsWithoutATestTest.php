<?php

declare(strict_types=1);

use App\Domain\Foundation\Provisioning\TenantProvisioner;
use App\Domain\Foundation\Tenancy\TenantLifecycle;
use App\Domain\Foundation\Tenancy\TenantState;
use App\Domain\Org\Structure\QueueWriter;
use App\Domain\Org\Structure\TeamWriter;
use App\Domain\Rbac\FourEyes;
use App\Domain\Rbac\RoleAdministration;
use App\Domain\Rbac\RoleSeeder;
use App\Domain\Sms\Broadcasts\BroadcastWriter;
use App\Domain\Sms\Gateways\FixtureGatewaySeeder;
use App\Domain\Sms\Gateways\GatewayWriter;
use App\Domain\Sms\Routing\RouteWriter;
use App\Domain\Telegram\Api\TelegramApi;
use App\Models\PendingGrant;
use App\Models\Role;
use App\Models\SmsTemplate;
use App\Models\TelegramBot;
use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Settings\SettingsRepository;
use App\Support\Tenancy\TenantKeyIssuer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/AuditSupport.php';
require_once __DIR__.'/../Sms/PipelineSupport.php';

/*
| Doc 17 US-07, NFR-06: the audited actions that no test of their own document performed when
| ci/audit-matrix.php first looked. Each one goes through its real door.
*/

/** The one entry of this action: who, about what, and what it says. */
function onlyEntry(string $key): array
{
    $row = DB::table('audit_log')->where('action_key', $key)->sole();

    return ['by' => $row->actor_id, 'type' => $row->actor_type, 'about' => $row->entity_id, 'visibility' => $row->visibility] + (array) json_decode($row->payload, true);
}

it('Doc 14: a gateway, a route and a draft broadcast that are changed or taken away leave an entry', function (): void {
    $scene = smsPipeScene(['sms.send', 'tickets.view', 'sms.templates.view', 'sms.gateways.manage']);
    $by = $scene['user']->identifier();
    ['geezsms' => $gateway, 'reference' => $other, 'route' => $route] = app(FixtureGatewaySeeder::class)->seed($by);

    app(RouteWriter::class)->update($route, ['fallback_gateway_ids' => []], $by);
    expect(onlyEntry('sms.route.updated'))->toMatchArray(['by' => $by, 'about' => $route->identifier()]);
    app(RouteWriter::class)->deactivate($route, $by);
    expect(onlyEntry('sms.route.deactivated'))->toMatchArray(['by' => $by, 'about' => $route->identifier()]);

    app(GatewayWriter::class)->update($gateway, ['name' => 'Renamed fixture'], $by);
    expect(onlyEntry('sms.gateway.updated'))->toMatchArray(['by' => $by, 'about' => $gateway->identifier(), 'fields' => ['name']]);
    app(GatewayWriter::class)->softDelete($other, $by);
    expect(onlyEntry('sms.gateway.deleted'))->toMatchArray(['by' => $by, 'about' => $other->identifier()]);

    $template = SmsTemplate::query()->where('event', 'service_announcement')->where('language', 'en')->firstOrFail();
    $broadcast = app(BroadcastWriter::class)->create('Fixture draft', $template->identifier(), [], $scene['user']);
    app(BroadcastWriter::class)->update($broadcast, ['name' => 'Fixture draft, renamed'], $scene['user']);
    expect(onlyEntry('sms.broadcast.updated'))->toMatchArray(['by' => $by, 'about' => $broadcast->identifier(), 'fields' => ['name']]);
});

it('Doc 14: "hold all sends" is a setting, and its change is a sensitive entry although a setting is routine', function (): void {
    createTenant();
    app(SettingsRepository::class)->set('sms.hold_all_sends', true, AuditActor::System);
    expect(onlyEntry('tenant.setting_changed'))->toMatchArray(['key' => 'sms.hold_all_sends', 'visibility' => 'high']);
});

it('Doc 11: a renamed team and a moved queue', function (): void {
    createTenant();
    $by = ticketActor(['org.teams.manage', 'org.queues.manage'], 'Fixture Structure Role')->identifier();
    $team = app(TeamWriter::class)->create('Payments', $by);
    app(TeamWriter::class)->update($team, ['name' => 'Payments and refunds'], $by);
    expect(onlyEntry('org.team.updated'))->toMatchArray(['by' => $by, 'about' => $team, 'changed' => ['name']]);

    $queue = (string) DB::table('departments')->where('id', departmentFixture('Payments'))->value('default_queue_id');
    app(QueueWriter::class)->update($queue, ['position' => 4], $by);
    expect(onlyEntry('org.queue.reordered'))->toMatchArray(['by' => $by, 'about' => $queue, 'new_position' => 4]);
});

it('Doc 03: a second person who refuses a strong permission', function (): void {
    createTenant();
    $asks = grantAllPermissions(User::factory()->create());
    $decides = User::factory()->create();
    $decides->forceFill(['role_id' => $asks->getAttribute('role_id')])->save();
    app(SettingsRepository::class)->set('rbac.four_eyes', true, AuditActor::System);
    $role = Role::create(['name' => 'Fixture Clerk', 'color' => 'role-manager', 'permissions' => ['tickets.view'], 'scopes' => ['tickets' => 'Dept']])->refresh();
    app(RoleAdministration::class)->update($asks, $role, ['name' => $role->name, 'description' => null, 'color' => $role->color, 'permissions' => ['tickets.view', 'customers.export'], 'scopes' => $role->scopes], $role->version, 'needed for the month');

    $request = PendingGrant::query()->sole();
    app(FourEyes::class)->reject($request, $decides);
    expect(onlyEntry('rbac.highrisk.rejected'))->toMatchArray(['by' => $decides->identifier(), 'about' => $request->identifier(), 'permission' => 'customers.export', 'requested_by' => $asks->identifier(), 'visibility' => 'high'])
        ->and($role->fresh()->permissions)->toBe(['tickets.view']);
});

it('Doc 05: looking at raw updates and sending a test message', function (): void {
    [$tenant, $person] = auditReader(['telegram.health.view', 'telegram.bots.manage'], 'Fixture Bot Keeper');
    $bot = TelegramBot::query()->create(['telegram_bot_id' => random_int(1_000_000, 9_999_999), 'username' => 'fixture_'.Str::random(6), 'display_name' => 'Fixture', 'mode' => 'business', 'bot_token' => '1234567:FAKECREDaudit']);
    $api = Mockery::mock(TelegramApi::class);
    $api->shouldReceive('call')->once()->withArgs(static fn (string $token, string $method, array $params): bool => $method === 'sendMessage' && $params['chat_id'] === '900001717')->andReturn(['message_id' => 1]);
    app()->instance(TelegramApi::class, $api);

    auditDoor($tenant, $person, 'GET', "telegram/bots/{$bot->id}/raw-updates")->assertOk();
    expect(onlyEntry('telegram.raw_updates_viewed'))->toMatchArray(['by' => $person->identifier(), 'about' => $bot->id]);
    auditDoor($tenant, $person, 'POST', "telegram/bots/{$bot->id}/send-test", ['chat_id' => '900001717'])->assertOk();
    expect(onlyEntry('telegram.test_message_sent'))->toMatchArray(['by' => $person->identifier(), 'about' => $bot->id]);
});

it('Doc 01: every key of a company that is archived is revoked, one entry each', function (): void {
    $tenant = createTenant();
    activateTenant($tenant);
    asTenant($tenant, function () use ($tenant): void {
        $keys = array_map(static fn (int $n): mixed => app(TenantKeyIssuer::class)->issue('api', "Fixture {$n}", AuditActor::PlatformAdmin)['key']->getKey(), [1, 2]);
        app(TenantLifecycle::class)->transition(tenant: $tenant, target: TenantState::Suspended, actor: AuditActor::PlatformAdmin, actorLabel: 'fixture', reason: 'fixture');
        app(TenantLifecycle::class)->transition(tenant: $tenant->refresh(), target: TenantState::Archived, actor: AuditActor::PlatformAdmin, actorLabel: 'fixture', reason: 'fixture');
        expect(DB::table('audit_log')->where('action_key', 'tenant.key_revoked')->pluck('entity_id')->all())->toEqualCanonicalizing($keys);
    });
});

it('Doc 01 FS-04: a step of the set-up that fails leaves an entry with the reference to quote', function (): void {
    app()->bind(RoleSeeder::class, static fn () => throw new RuntimeException('fixture failure'));
    $id = (string) Str::uuid7();
    try {
        expect(static fn () => app(TenantProvisioner::class)->provision(['name' => 'Fixture Broken', 'slug' => 'fixture-broken-'.Str::lower(Str::random(6)), 'region' => 'eu', 'language' => 'en', 'timezone' => 'UTC', 'currency' => 'ETB'], $id))->toThrow(RuntimeException::class, 'fixture failure');
        bindTenant($id);
        $entry = onlyEntry('tenant.provisioning_step_failed');
        expect($entry)->toMatchArray(['type' => 'system', 'about' => $id, 'step' => 'default_roles'])
            ->and($entry['error_ref'])->toBe(DB::table('tenant_provisioning_steps')->where('step', 'default_roles')->value('error_ref'));
    } finally {
        app()->offsetUnset(RoleSeeder::class);
    }
});
