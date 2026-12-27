<?php

declare(strict_types=1);

use App\Domain\Rbac\RoleSeeder;
use App\Domain\Rbac\RoleTemplates;
use App\Mail\InvitationMail;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Rbac\CapabilityCacheInvalidator;
use App\Support\Rbac\PermissionCatalog;
use App\Support\Tenancy\RlsSession;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| ADR 0022 — how a real company starts: `tenant:create`, the invitation, the Staff screen.
|--------------------------------------------------------------------------
*/

/** Forget everything the last request or command left behind, the way a new process starts. */
function onboardingFreshClient(): void
{
    auth('staff')->forgetUser();
    test()->flushSession();
    app(TenantContext::class)->clear();
    app(RlsSession::class)->clear();
}

/** @param array<string, mixed> $options */
function runTenantCreate(array $options): array
{
    onboardingFreshClient();
    $exit = Artisan::call('tenant:create', $options);
    $output = Artisan::output();
    // The next run looks the slug up on ANOTHER connection, exactly as in production.
    commitFixtures();
    onboardingFreshClient();

    return [$exit, $output];
}

/** @return list<string> tokens of the invitations queued for one address, oldest first */
function onboardingTokens(string $email): array
{
    $tokens = [];
    foreach (Mail::queued(InvitationMail::class, fn (InvitationMail $mail): bool => $mail->hasTo($email)) as $mail) {
        if (preg_match('/token=([0-9a-f]{64})/', $mail->inviteUrl, $found) === 1) {
            $tokens[] = $found[1];
        }
    }

    return $tokens;
}

function onboardingSetPassword(string $token, string $password): void
{
    onboardingFreshClient();
    test()->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.random_int(2, 250)])
        ->postJson('https://localhost/invitation', ['token' => $token, 'password' => $password, 'password_confirmation' => $password])
        ->assertOk()->assertExactJson(['status' => 'password_set']);
    onboardingFreshClient();
}

function onboardingLogin(string $email, string $password): Illuminate\Testing\TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.random_int(2, 250)])
        ->postJson('https://localhost/login', ['email' => $email, 'password' => $password]);
}

/** An active tenant with the seeded roles, and one person holding the named role. */
function staffTenant(string $roleName): array
{
    $tenant = createTenant();
    app(RoleSeeder::class)->seed();
    $actor = staffWithRole($roleName);
    activateTenant($tenant);

    return [$tenant, $actor];
}

function staffWithRole(string $roleName, array $attributes = []): User
{
    $user = User::factory()->create();
    $user->forceFill(['role_id' => staffRoleId($roleName), 'password_set_at' => '2026-01-01T00:00:00Z', ...$attributes])->save();
    app(CapabilityCacheInvalidator::class)->forgetUser($user);

    return $user;
}

function staffRoleId(string $name): string
{
    return Role::query()->where('name', $name)->firstOrFail()->identifier();
}

/** @return array<string, string> */
function newPerson(array $overrides = []): array
{
    return ['name' => 'Fixture Agent', 'email' => 'agent-'.Str::lower(Str::random(8)).'@fixture.example', 'locale' => 'am', 'role_id' => $overrides['role_id'] ?? staffRoleId('Agent'), ...$overrides];
}

beforeEach(function (): void {
    Mail::fake();
    Http::fake(['*' => Http::response('', 200)]);
});

it('starts a real company end to end: tenant created, admin invited, password set, login, agent added, placed in a department and a queue, agent opens the inbox', function (): void {
    $suffix = Str::lower(Str::random(8));
    $adminEmail = "owner-{$suffix}@fixture.example";
    $agentEmail = "agent-{$suffix}@fixture.example";
    $tenantId = null;

    try {
        [$exit, $output] = runTenantCreate(['--name' => "Fixture Bets {$suffix}", '--admin-name' => 'Fixture Owner', '--admin-email' => $adminEmail]);
        expect($exit)->toBe(0, $output);

        $tenantId = (string) DB::connection('pgsql_platform')->table('tenants')->where('slug', "fixture-bets-{$suffix}")->value('id');
        expect(DB::connection('pgsql_platform')->table('tenants')->where('id', $tenantId)->value('state'))->toBe('active');

        $adminTokens = onboardingTokens($adminEmail);
        expect($adminTokens)->toHaveCount(1)
            // C-13: the link is a credential, so the terminal never shows it.
            ->and($output)->not->toContain($adminTokens[0]);

        // Invited is not signed in: nobody can log in before the person chose a password.
        onboardingLogin($adminEmail, 'any-guess-at-all')->assertStatus(422);
        onboardingSetPassword($adminTokens[0], 'Owner-Chosen-Password-1');
        onboardingLogin($adminEmail, 'Owner-Chosen-Password-1')->assertOk();

        [$admin, $agentRole, $department, $queue] = asTenant($tenantId, fn (): array => [
            User::query()->where('email', $adminEmail)->firstOrFail(),
            staffRoleId('Agent'),
            (string) DB::table('departments')->where('slug', 'payments')->value('id'),
            (string) DB::table('departments')->where('slug', 'payments')->value('default_queue_id'),
        ]);
        onboardingFreshClient();

        // The first admin adds an agent on the Staff screen…
        test()->actingAs($admin, 'staff')->get('https://localhost/admin/staff')->assertOk();
        $created = test()->actingAs($admin, 'staff')->postJson('https://localhost/api/staff/admin/users', [
            'name' => 'Fixture Agent', 'email' => Str::upper($agentEmail), 'locale' => 'am', 'role_id' => $agentRole,
        ])->assertStatus(201)->assertJson(['invitation_sent' => true]);
        $agentId = $created->json('id');

        // …and places them, before the agent ever signed in.
        test()->actingAs($admin, 'staff')->postJson("https://localhost/admin/organization/departments/{$department}/access", ['user_id' => $agentId])->assertSuccessful();
        test()->actingAs($admin, 'staff')->postJson("https://localhost/admin/organization/queues/{$queue}/members/add", ['user_id' => $agentId])->assertSuccessful();
        $org = test()->actingAs($admin, 'staff')->get('https://localhost/admin/organization')->assertOk()->viewData('page')['props'];
        expect(collect($org['staff'])->pluck('id'))->toContain($agentId)
            ->and(collect(collect($org['departments'])->firstWhere('id', $department)['people'])->pluck('id'))->toContain($agentId)
            ->and(collect(collect($org['queues'])->firstWhere('id', $queue)['members'])->pluck('user_id'))->toContain($agentId);

        // The agent's own door, with their own password.
        onboardingSetPassword(onboardingTokens($agentEmail)[0], 'Agent-Chosen-Password-1');
        onboardingLogin($agentEmail, 'Agent-Chosen-Password-1')->assertOk();
        $agent = asTenant($tenantId, fn (): User => User::query()->findOrFail($agentId));
        onboardingFreshClient();
        test()->actingAs($agent, 'staff')->get('https://localhost/inbox')->assertOk();
        // An agent is not an admin.
        test()->actingAs($agent, 'staff')->get('https://localhost/admin/staff')->assertStatus(403);

        $trail = asTenant($tenantId, fn (): array => DB::table('audit_log')->where('action_key', 'auth.user.created')
            ->orderBy('id')->get(['actor_type', 'actor_id', 'entity_id'])->map(fn (object $row): array => (array) $row)->all());
        expect($trail)->toHaveCount(2)
            ->and(collect($trail)->firstWhere('entity_id', $admin->identifier())['actor_type'])->toBe('system')
            ->and(collect($trail)->firstWhere('entity_id', $agentId)['actor_id'])->toBe($admin->identifier());
    } finally {
        onboardingFreshClient();
        cleanupTenants(array_values(array_filter([$tenantId])));
    }
});

it('is safe to run twice: one company, one owner, one email; --resend replaces the link; another owner or another name on the same id is refused', function (): void {
    $slug = 'fixture-twice-'.Str::lower(Str::random(8));
    $email = "{$slug}@fixture.example";
    $options = ['--name' => 'Fixture Twice', '--slug' => $slug, '--admin-name' => 'Fixture Owner', '--admin-email' => $email];
    $platform = DB::connection('pgsql_platform');

    try {
        expect(runTenantCreate($options)[0])->toBe(0)
            ->and(runTenantCreate($options)[0])->toBe(0);
        expect(onboardingTokens($email))->toHaveCount(1, 'the second run sent a second email');

        expect(runTenantCreate([...$options, '--resend' => true])[0])->toBe(0);
        $tokens = onboardingTokens($email);
        expect($tokens)->toHaveCount(2)->and($tokens[1])->not->toBe($tokens[0]);

        // Somebody else's address on an existing company must never become an owner there.
        expect(runTenantCreate([...$options, '--admin-email' => "other-{$email}"])[0])->toBe(1)
            ->and(runTenantCreate([...$options, '--name' => 'A Different Company'])[0])->toBe(1);

        expect($platform->table('tenants')->where('slug', $slug)->count())->toBe(1)
            ->and($platform->table('users')->where('tenant_id', $platform->table('tenants')->where('slug', $slug)->value('id'))->count())->toBe(1);
    } finally {
        onboardingFreshClient();
        cleanupTenants($platform->table('tenants')->where('slug', $slug)->pluck('id')->all());
    }
});

it('works in production, refuses there when the invitation could not be opened or sent, and has no password option', function (): void {
    $slug = 'fixture-prod-'.Str::lower(Str::random(8));
    $options = ['--name' => 'Fixture Prod', '--slug' => $slug, '--admin-name' => 'Fixture Owner', '--admin-email' => "{$slug}@fixture.example"];
    $platform = DB::connection('pgsql_platform');
    $environment = app()->environment();

    try {
        app()->detectEnvironment(static fn (): string => 'production');

        config(['app.url' => 'http://localhost', 'mail.default' => 'smtp']);
        expect(runTenantCreate($options)[0])->toBe(1);
        config(['app.url' => 'https://support.fixture.example', 'mail.default' => 'log']);
        expect(runTenantCreate($options)[0])->toBe(1);
        expect($platform->table('tenants')->where('slug', $slug)->count())->toBe(0, 'a refused run still created a company');

        config(['mail.default' => 'smtp']);
        expect(runTenantCreate($options)[0])->toBe(0);
        expect($platform->table('tenants')->where('slug', $slug)->value('state'))->toBe('active');
    } finally {
        app()->detectEnvironment(static fn (): string => $environment);
        onboardingFreshClient();
        cleanupTenants($platform->table('tenants')->where('slug', $slug)->pluck('id')->all());
    }

    $names = array_keys(Artisan::all()['tenant:create']->getDefinition()->getOptions());
    expect(array_filter($names, static fn (string $name): bool => str_contains($name, 'pass')))->toBe([]);
});

it('refuses a person without admin.users.manage on every Staff door', function (): void {
    [, $agent] = staffTenant('Agent');
    $colleague = staffWithRole('Agent', ['password_set_at' => null]);
    $body = newPerson();
    $as = fn () => test()->actingAs($agent, 'staff');

    $as()->get('https://localhost/admin/staff')->assertStatus(403);
    $as()->postJson('https://localhost/api/staff/admin/users', $body)->assertStatus(403);
    $as()->postJson("https://localhost/api/staff/admin/users/{$colleague->identifier()}/invitation")->assertStatus(403);
    $as()->putJson("https://localhost/api/staff/admin/users/{$colleague->identifier()}/role", ['role_id' => $body['role_id']])->assertStatus(403);
    $as()->postJson("https://localhost/api/staff/admin/users/{$colleague->identifier()}/disable")->assertStatus(403);
    Mail::assertNothingQueued();
});

it('answers 404 for another tenant\'s person and another tenant\'s role, and never lists them', function (): void {
    [$other, $foreigner] = staffTenant('Agent');
    $foreignRole = asTenant($other, fn (): string => staffRoleId('Agent'));
    asTenant($other, fn () => $foreigner->forceFill(['password_set_at' => null])->save());

    [$tenant, $owner] = staffTenant(RoleTemplates::SUPER_ADMIN);
    app(App\Domain\Org\Seeding\OrganizationSeeder::class)->seed();
    $body = newPerson();
    $queue = (string) DB::table('departments')->where('slug', 'payments')->value('default_queue_id');
    $department = (string) DB::table('departments')->where('slug', 'payments')->value('id');
    $id = $foreigner->identifier();
    $as = fn () => test()->actingAs($owner, 'staff');

    $as()->postJson("https://localhost/api/staff/admin/users/{$id}/invitation")->assertStatus(404);
    $as()->postJson("https://localhost/api/staff/admin/users/{$id}/disable")->assertStatus(404);
    $as()->postJson("https://localhost/api/staff/admin/users/{$id}/unlock")->assertStatus(404);
    $as()->putJson("https://localhost/api/staff/admin/users/{$id}/role", ['role_id' => $body['role_id']])->assertStatus(404);
    $as()->postJson('https://localhost/api/staff/admin/users', [...$body, 'role_id' => $foreignRole])->assertStatus(404);
    $as()->postJson("https://localhost/admin/organization/queues/{$queue}/members/add", ['user_id' => $id])->assertStatus(404);
    $as()->postJson("https://localhost/admin/organization/departments/{$department}/access", ['user_id' => $id])->assertStatus(404);

    $listed = $as()->get('https://localhost/admin/staff')->assertOk()->viewData('page')['props']['people'];
    expect(collect($listed)->pluck('id')->all())->toBe([$owner->identifier()]);
    bindTenant($tenant);
    Mail::assertNothingQueued();
});

it('lets nobody hand out more access than they hold: a missing key or a wider scope is refused for a new person and for a role change', function (): void {
    [$tenant, $admin] = staffTenant('Admin');
    $colleague = staffWithRole('Agent');
    $owner = staffRoleId(RoleTemplates::SUPER_ADMIN);
    $as = fn (User $actor) => test()->actingAs($actor, 'staff');

    // A key the actor lacks: Admin is not Super Admin.
    $as($admin)->postJson('https://localhost/api/staff/admin/users', newPerson(['role_id' => $owner]))->assertStatus(403);
    $as($admin)->putJson("https://localhost/api/staff/admin/users/{$colleague->identifier()}/role", ['role_id' => $owner])->assertStatus(403);
    // …not even for themselves.
    $as($admin)->putJson("https://localhost/api/staff/admin/users/{$admin->identifier()}/role", ['role_id' => $owner])->assertStatus(403);

    // The same keys with a wider scope.
    bindTenant($tenant);
    $scopes = ['tickets' => 'Dept', 'conversations' => 'Dept', 'customers' => 'Dept', 'reports' => 'Dept'];
    $keys = ['admin.users.manage', 'tickets.view'];
    expect(app(PermissionCatalog::class)->all()['tickets.view']->scoped)->toBeTrue();
    $narrow = Role::query()->create(['name' => 'Fixture Dept Manager', 'color' => 'role-agent', 'permissions' => $keys, 'scopes' => $scopes]);
    $wide = Role::query()->create(['name' => 'Fixture Wide', 'color' => 'role-agent', 'permissions' => ['tickets.view'], 'scopes' => [...$scopes, 'tickets' => 'All']]);
    $same = Role::query()->create(['name' => 'Fixture Same', 'color' => 'role-agent', 'permissions' => ['tickets.view'], 'scopes' => $scopes]);
    $manager = staffWithRole($narrow->name);

    $as($manager)->postJson('https://localhost/api/staff/admin/users', newPerson(['role_id' => $wide->identifier()]))->assertStatus(403);
    $as($manager)->postJson('https://localhost/api/staff/admin/users', newPerson(['role_id' => $same->identifier()]))->assertStatus(201);

    // The page offers exactly what the door accepts.
    $offered = collect($as($manager)->get('https://localhost/admin/staff')->viewData('page')['props']['roles'])->where('assignable', true)->pluck('name')->all();
    expect($offered)->toContain('Fixture Same')->and($offered)->not->toContain('Fixture Wide')->and($offered)->not->toContain('Admin');

    bindTenant($tenant);
    expect(User::query()->findOrFail($colleague->identifier())->getAttribute('role_id'))->toBe(staffRoleId('Agent'));
});

it('resends only to someone still waiting, refuses a repeated email in the reader\'s language, and shows the honest status', function (): void {
    [$tenant, $owner] = staffTenant(RoleTemplates::SUPER_ADMIN);
    $owner->forceFill(['locale' => 'am'])->save();
    $body = newPerson();
    $as = fn () => test()->actingAs($owner, 'staff');

    $id = $as()->postJson('https://localhost/api/staff/admin/users', $body)->assertStatus(201)->json('id');
    $as()->postJson("https://localhost/api/staff/admin/users/{$id}/invitation")->assertOk();
    expect(onboardingTokens($body['email']))->toHaveCount(2);

    $as()->postJson('https://localhost/api/staff/admin/users', [...$body, 'email' => Str::upper($body['email'])])
        ->assertStatus(422)->assertJsonPath('errors.email.0', __('staff.error.email_taken', [], 'am'));
    $as()->postJson('https://localhost/api/staff/admin/users', [...$body, 'email' => 'not-an-address'])
        ->assertStatus(422)->assertJsonPath('errors.email.0', __('staff.error.email', [], 'am'));

    bindTenant($tenant);
    $active = staffWithRole('Agent');
    $disabled = staffWithRole('Agent', ['password_set_at' => null, 'disabled_at' => '2026-01-01T00:00:00Z']);
    $as()->postJson("https://localhost/api/staff/admin/users/{$active->identifier()}/invitation")->assertStatus(422);
    $as()->postJson("https://localhost/api/staff/admin/users/{$disabled->identifier()}/invitation")->assertStatus(422);

    $status = collect($as()->get('https://localhost/admin/staff')->viewData('page')['props']['people'])->pluck('status', 'id');
    expect($status[$id])->toBe('invited')->and($status[$active->identifier()])->toBe('active')->and($status[$disabled->identifier()])->toBe('disabled');
});
