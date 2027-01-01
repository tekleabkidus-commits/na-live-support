<?php

declare(strict_types=1);

use App\Domain\Org\Seeding\OrganizationSeeder;
use App\Models\Role;
use App\Models\User;
use App\Support\Problem\RefusalText;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| The text of a database error is no answer (Doc 01 C-04, SEC)
|--------------------------------------------------------------------------
|
| It holds the question with its values. These doors show the text of a refusal, and an error of the database is a
| RuntimeException too: it ends like at every other door, as "Server Error" without a text, and is written into the log.
*/

const INSIDE_REASON = 'Fixture reason that only the database error would repeat.';

/** The server itself refuses the first write to one of the tables: the row rule cannot read this company. */
function theDatabaseRefusesAWrite(): void
{
    $first = true;
    DB::connection()->beforeExecuting(function (string $query, array $bindings, Connection $connection) use (&$first): void {
        if ($first && preg_match('/^(insert into|update|delete from) "(roles|user_permission_overrides|pending_grants|user_departments|queue_members)"/', $query) === 1) {
            $first = false;
            $connection->getPdo()->exec("SELECT set_config('app.tenant_id', 'no company', true)");
        }
    });
}

it('answers a database error at a door for rights and queues without its text, and not as a refusal', function (string $method, Closure $url, array $body, bool $granted = false): void {
    config(['app.debug' => false]);
    $tenant = createTenant();
    app(OrganizationSeeder::class)->seed();
    $department = DB::table('departments')->where('slug', 'payments')->first(['id', 'default_queue_id']);
    $admin = grantAllPermissions(User::factory()->create());
    $agent = User::factory()->create();
    $role = Role::create(['name' => 'Fixture Inside', 'color' => 'role-agent', 'permissions' => ['tickets.view'], 'scopes' => ['tickets' => 'Own']])->refresh();
    activateTenant($tenant);
    $at = ['queue' => $department->default_queue_id, 'department' => $department->id, 'agent' => $agent->identifier(), 'role' => $role->identifier()];
    if ($granted) {
        bindTenant($tenant);
        DB::table('pending_grants')->insert([
            'id' => $at['grant'] = (string) Str::uuid7(), 'tenant_id' => $tenant->identifier(), 'subject_type' => 'override', 'user_id' => $agent->identifier(), 'permission' => 'customers.merge',
            'requested_by' => $agent->identifier(), 'reason' => INSIDE_REASON, 'expires_at' => DB::raw("now() + interval '1 hour'"),
        ]);
        $this->actingAs($admin, 'staff')->postJson('https://localhost/inbox/queues/'.$at['queue'].'/pull-in', ['user_id' => $at['agent'], 'reason' => INSIDE_REASON])->assertCreated();
        bindTenant($tenant);
        $at['override'] = (string) DB::table('user_permission_overrides')->where('user_id', $at['agent'])->value('id');
    }
    theDatabaseRefusesAWrite();

    $answer = $this->actingAs($admin, 'staff')->json($method, 'https://localhost/'.$url($at), array_map(static fn (mixed $v): mixed => $v instanceof Closure ? $v($at) : $v, $body));

    expect($answer->getContent())->not->toContain('SQLSTATE')->not->toContain('tenant_id')->not->toContain(INSIDE_REASON);
    $answer->assertStatus(500);
})->with([
    'pull-in' => ['POST', fn (array $at): string => "inbox/queues/{$at['queue']}/pull-in", ['user_id' => fn (array $at): string => $at['agent'], 'reason' => INSIDE_REASON]],
    'end of a pull-in' => ['POST', fn (array $at): string => "inbox/queues/{$at['queue']}/pull-in/{$at['agent']}/end", [], true],
    'department access' => ['POST', fn (array $at): string => "admin/organization/departments/{$at['department']}/access", ['user_id' => fn (array $at): string => $at['agent']]],
    'an override' => ['POST', fn (array $at): string => "api/staff/admin/users/{$at['agent']}/overrides", ['permission' => 'customers.merge', 'effect' => 'allow', 'reason' => INSIDE_REASON]],
    'an override taken back' => ['DELETE', fn (array $at): string => "api/staff/admin/users/{$at['agent']}/overrides/{$at['override']}", [], true],
    'a second approval' => ['POST', fn (array $at): string => "api/staff/admin/pending-grants/{$at['grant']}/reject", [], true],
    'a new role' => ['POST', fn (array $at): string => 'api/staff/admin/roles', ['name' => 'Fixture Inside New', 'color' => 'role-agent', 'permissions' => ['tickets.view'], 'scopes' => ['tickets' => 'Own'], 'reason' => INSIDE_REASON]],
    'a changed role' => ['PUT', fn (array $at): string => "api/staff/admin/roles/{$at['role']}", ['name' => 'Fixture Inside', 'color' => 'role-agent', 'permissions' => ['tickets.view', 'tickets.reply'], 'scopes' => ['tickets' => 'Own'], 'version' => 1, 'reason' => INSIDE_REASON]],
]);

it('shows the text of our own refusal; an error of the database or of the cache goes on', function (): void {
    expect(RefusalText::of(new RuntimeException('fixture: our own words')))->toBe('fixture: our own words')
        ->and(fn () => RefusalText::of(new PDOException('fixture: the text of the database')))->toThrow(PDOException::class)
        ->and(fn () => RefusalText::of(new RedisException('fixture: the text of the cache')))->toThrow(RedisException::class);
});
