<?php

declare(strict_types=1);

use App\Domain\Inbox\Status\AgentStatus;
use App\Domain\Reports\Live\FloorPoke;
use App\Domain\Reports\Live\FloorView;
use App\Models\Role;
use App\Models\User;
use App\Support\Rbac\CapabilityCacheInvalidator;
use App\Support\Tenancy\RlsSession;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\Support\LiveScene;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
| The floor of Database\Seeders\Support\LiveScene and the people who look at it, for the Live*Test files of Doc 15. The
| scene is committed, because the platform connection writes it: call cleanupTenants($GLOBALS['live_tenants']) afterwards.
*/

/** @return array{scene: LiveScene, boss: User, tenant: string} */
function liveScene(): array
{
    $tenant = createTenant();
    $GLOBALS['live_tenants'][] = $tenant->identifier();
    $boss = grantAllPermissions(User::factory()->create(['name' => 'Marta Fixture']));
    $people = [];
    foreach (['sara' => 'Sara Fixture', 'hana' => 'ሃና Fixture', 'abel' => 'Abel Fixture'] as $key => $name) {
        $people[$key] = grantPermissions(User::factory()->create(['name' => $name]), ['tickets.view', 'conversations.view', 'tickets.reply', 'tickets.note'], 'Live agent');
    }
    activateTenant($tenant);
    commitFixtures();
    $scene = new LiveScene($tenant->identifier(), $people);
    bindTenant($tenant);
    $scene->present('sara', 'hana');
    app(AgentStatus::class)->set($people['abel'], 'away');

    return ['scene' => $scene, 'boss' => $boss, 'tenant' => $tenant->identifier()];
}

/**
 * A supervisor with this scope in the reports.
 *
 * @param  list<string>  $departments
 * @param  list<string>  $more
 */
function supervisor(string $scope, array $departments = [], array $more = [], ?string $team = null): User
{
    $role = Role::query()->create(['name' => 'Live '.$scope.' '.uniqid(), 'color' => 'role-agent', 'permissions' => ['tickets.view', 'conversations.view', 'reports.view', 'reports.supervisor.live', ...$more],
        'scopes' => ['tickets' => $scope, 'conversations' => $scope, 'customers' => $scope, 'reports' => $scope]]);
    $user = User::factory()->create(['name' => 'Leader Fixture']);
    $user->forceFill(['role_id' => $role->getKey()])->save();
    foreach ($departments as $department) {
        DB::connection('pgsql_platform')->table('user_departments')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $user->getAttribute('tenant_id'), 'user_id' => $user->identifier(), 'department_id' => $department, 'kind' => 'direct']);
    }
    if ($team !== null) {
        DB::connection('pgsql_platform')->table('team_members')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $user->getAttribute('tenant_id'), 'user_id' => $user->identifier(), 'team_id' => $team]);
    }
    app(CapabilityCacheInvalidator::class)->forgetUser($user);

    return $user;
}

/** @return array<string, mixed> the floor as this person gets it, read anew */
function floorSeenBy(User $user, ?string $department = null): array
{
    FloorPoke::changed();
    usleep(1_050_000 - (int) (microtime(true) * 1e6) % 1_000_000); // the next second: the store reads the truth once a second

    /** @var array<string, mixed> $seen */
    $seen = json_decode((string) json_encode(app(FloorView::class)->for($user, $department)), true);

    return $seen;
}

/**
 * One request of this person, as their browser sends it: nothing of the test's own company stays bound.
 *
 * @param  array<string, mixed>  $body
 */
function knockAs(User $user, string $method, string $path, array $body = []): TestResponse
{
    app(TenantContext::class)->clear();
    app(RlsSession::class)->clear();

    return test()->actingAs($user, 'staff')->json($method, 'https://localhost'.$path, $body);
}
