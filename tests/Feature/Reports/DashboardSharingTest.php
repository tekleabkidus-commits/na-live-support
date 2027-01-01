<?php

declare(strict_types=1);

use App\Domain\Reports\Store\Filler;
use App\Domain\Reports\Store\Projector;
use App\Models\Role;
use App\Models\User;
use App\Support\Rbac\CapabilityCacheInvalidator;
use Database\Seeders\Support\ReportWorld;
use Illuminate\Support\Facades\DB;

/*
 | Doc 15 FR-14, FR-15, BR-04, SEC-01, US-03, AC-03, AC-04, EC-05, EC-11; design B5-F14, B5-H07 … H09, H12: one shared
 | board, looked at by people with different scopes and rights. The numbers below are worked out by hand.
 */

/** @param list<string> $permissions */
function boardPerson(string $level, array $permissions, string $role): User
{
    $made = Role::query()->firstOrCreate(['name' => $role], ['color' => 'role-agent', 'permissions' => $permissions, 'scopes' => ['tickets' => $level, 'conversations' => $level, 'customers' => $level, 'reports' => $level]]);
    $user = User::factory()->create();
    $user->forceFill(['role_id' => $made->getKey()])->save();
    app(CapabilityCacheInvalidator::class)->forgetUser($user);

    return $user;
}

/** @return array<string, mixed> */
function boardNumbers(User $user, string $board, ReportWorld $w): array
{
    return test()->actingAs($user, 'staff')->getJson("https://localhost/reports/dashboards/{$board}/panels?".http_build_query(['preset' => 'custom', 'from' => $w->day(0, ''), 'to' => $w->day(6, '')]))->assertOk()->json('panels');
}

/** What a table or leaderboard shows: name → value. */
function boardRows(array $panel, string $metric): array
{
    $out = [];
    foreach ($panel['rows'] ?? [] as $row) {
        $out[$row['group'][0]['label']] = $row['cells'][$metric]['value'] ?? null;
    }
    ksort($out);

    return $out;
}

test('one shared board is counted for each viewer: company, department, team, own (AC-03)', function (): void {
    $tenant = activateTenant(createTenant());
    $w = new ReportWorld($tenant->identifier());
    $all = ['reports.view', 'reports.dashboards.create', 'reports.dashboards.share', 'reports.agents.individual'];
    $boss = boardPerson('All', $all, 'Boss');
    $lead = boardPerson('Dept', ['reports.view', 'reports.agents.individual'], 'Lead');
    $teamLead = boardPerson('Team', ['reports.view'], 'Team lead');
    $agent = boardPerson('Own', ['reports.view'], 'Agent');
    $nobody = boardPerson('All', ['tickets.view'], 'No reports');
    commitFixtures();
    try {
        [$payments, $paymentsQueue] = $w->department('Payments', 4);
        [$games, $gamesQueue] = $w->department('Games', 4);
        $crew = $w->team('Payments crew');
        $w->insert('user_departments', ['user_id' => $lead->identifier(), 'department_id' => $games, 'kind' => 'direct']);
        $w->insert('team_members', ['team_id' => $crew, 'user_id' => $teamLead->identifier()]);
        $w->insert('team_members', ['team_id' => $crew, 'user_id' => $agent->identifier()]);
        $w->insert('queue_teams', ['queue_id' => $paymentsQueue, 'team_id' => $crew]);
        // Payments: three tickets, two of them the agent's. Games: two, both the lead's.
        foreach ([[$payments, $paymentsQueue, $agent], [$payments, $paymentsQueue, $agent], [$payments, $paymentsQueue, $boss], [$games, $gamesQueue, $lead], [$games, $gamesQueue, $lead]] as $i => [$department, $queue, $who]) {
            $w->ticket($w->day($i, '09:00:00'), $w->chat($w->customer('C'.$i)), ['department_id' => $department])
                ->waits($w->day($i, '09:00:00'), $queue)->assigned($w->day($i, '09:01:00'), $who->identifier())->reply($w->day($i, '09:05:00'), $who->identifier())->resolved($w->day($i, '09:30:00'), $who->identifier())->save();
        }
        bindTenant($tenant);
        app(Filler::class)->fill();
        app(Projector::class)->drain();

        $board = test()->actingAs($boss, 'staff')->postJson('https://localhost/reports/dashboards', ['name' => 'Department performance', 'ask' => ['preset' => 'last_30_days'], 'widgets' => [
            ['id' => 'total', 'x' => 0, 'y' => 0, 'w' => 3, 'h' => 2, 'spec' => ['type' => 'kpi_card', 'metrics' => ['tickets.resolved']]],
            ['id' => 'queues', 'x' => 3, 'y' => 0, 'w' => 5, 'h' => 5, 'spec' => ['type' => 'table', 'metrics' => ['tickets.resolved'], 'by' => ['department']]],
            ['id' => 'people', 'x' => 8, 'y' => 0, 'w' => 4, 'h' => 5, 'spec' => ['type' => 'leaderboard', 'metrics' => ['tickets.resolved'], 'by' => ['agent']]],
        ]])->assertCreated()->json('id');
        test()->putJson("https://localhost/reports/dashboards/{$board}/sharing", ['version' => 1, 'sharing' => 'tenant'])->assertOk();

        $seen = [];
        foreach (['boss' => $boss, 'lead' => $lead, 'team lead' => $teamLead, 'agent' => $agent] as $name => $user) {
            $panels = boardNumbers($user, $board, $w);
            $seen[$name] = ['total' => $panels['total']['metrics'][0]['total']['value'], 'queues' => boardRows($panels['queues'], 'tickets.resolved'), 'people' => $panels['people']['state'] === 'ok' ? boardRows($panels['people'], 'tickets.resolved') : $panels['people']['state']];
        }
        $names = fn (array $of): array => tap($of, fn (array &$rows) => ksort($rows));
        expect($seen['boss'])->toEqual(['total' => 5, 'queues' => ['Games' => 2, 'Payments' => 3], 'people' => $names([$agent->name => 2, $boss->name => 1, $lead->name => 2])])
            ->and($seen['lead'])->toEqual(['total' => 2, 'queues' => ['Games' => 2], 'people' => [$lead->name => 2]])
            ->and($seen['team lead'])->toEqual(['total' => 3, 'queues' => ['Payments' => 3], 'people' => 'restricted'])
            ->and($seen['agent'])->toEqual(['total' => 2, 'queues' => ['Payments' => 2], 'people' => [$agent->name => 2]]);

        // AC-04: a person without the right gets the lock and nothing of what is behind it, no name and no number.
        $locked = boardNumbers($teamLead, $board, $w)['people'];
        expect(array_intersect(['rows', 'metrics', 'count'], array_keys($locked)))->toBe([]);
        expect(json_encode($locked))->not->toContain($agent->name)->not->toContain($agent->identifier());

        // FR-15: "as Team lead" shows the owner the same lock before anybody asks, and no more than the role would see.
        bindTenant($tenant);
        $role = Role::query()->where('name', 'Team lead')->firstOrFail();
        $as = test()->actingAs($boss, 'staff')->postJson('https://localhost/reports/dashboards/preview', ['as' => $role->identifier(), 'ask' => ['preset' => 'custom', 'from' => $w->day(0, ''), 'to' => $w->day(6, '')], 'widgets' => [
            ['id' => 'people', 'x' => 0, 'y' => 0, 'w' => 4, 'h' => 5, 'spec' => ['type' => 'leaderboard', 'metrics' => ['tickets.resolved'], 'by' => ['agent']]],
            ['id' => 'total', 'x' => 0, 'y' => 0, 'w' => 4, 'h' => 5, 'spec' => ['type' => 'kpi_card', 'metrics' => ['tickets.resolved']]],
        ]])->assertOk()->json('panels');
        expect($as['people']['state'])->toBe('restricted')->and($as['total']['state'])->toBe('empty'); // the owner is in no team

        // EC-05: shared with the company, seen by somebody whose role has no reports: a page that says so, and nothing else.
        test()->actingAs($nobody, 'staff')->get("https://localhost/reports/dashboards/{$board}")->assertStatus(403)->assertInertia(fn ($page) => $page->component('Reports/Dashboard', shouldExist: false)
            ->where('restricted', ['name' => 'Department performance', 'owner' => $boss->name])->missing('board')->missing('screens'));
        test()->getJson("https://localhost/reports/dashboards/{$board}/panels")->assertStatus(403);
        test()->actingAs($boss, 'staff')->get('https://localhost/reports/dashboards')->assertInertia(fn ($page) => $page
            ->where('boards.0.shareHealth', ['people' => 4, 'shut_out' => 1, 'partly' => 1, 'widgets' => [['id' => 'people', 'people' => 1]]]));
    } finally {
        cleanupTenants([$tenant->identifier()]);
    }
});

test('a role that loses its right to reports turns the board into the placeholder, not into an old picture (EC-05)', function (): void {
    activateTenant(createTenant());
    $owner = grantAllPermissions(User::factory()->create());
    $viewer = boardPerson('All', ['reports.view'], 'Viewer');
    $board = test()->actingAs($owner, 'staff')->postJson('https://localhost/reports/dashboards', ['name' => 'Shared', 'widgets' => [], 'ask' => ['preset' => 'today']])->json('id');
    test()->putJson("https://localhost/reports/dashboards/{$board}/sharing", ['version' => 1, 'sharing' => 'tenant'])->assertOk();
    test()->actingAs($viewer, 'staff')->get("https://localhost/reports/dashboards/{$board}")->assertOk()->assertInertia(fn ($page) => $page->where('board.mine', false)->where('shareHealth', null));

    bindTenant($owner->tenantId());
    Role::query()->where('name', 'Viewer')->firstOrFail()->forceFill(['permissions' => ['tickets.view']])->save();
    app(CapabilityCacheInvalidator::class)->forgetUser($viewer);

    test()->actingAs($viewer->fresh(), 'staff')->get("https://localhost/reports/dashboards/{$board}")->assertStatus(403)->assertInertia(fn ($page) => $page->has('restricted')->missing('board'));
    test()->actingAs($owner, 'staff')->get("https://localhost/reports/dashboards/{$board}")->assertInertia(fn ($page) => $page->where('shareHealth.shut_out', 1));
});

test('a board shared with a team is seen by its members only, and a private one by nobody', function (): void {
    $tenant = activateTenant(createTenant());
    $w = new ReportWorld($tenant->identifier());
    $owner = grantAllPermissions(User::factory()->create());
    $member = boardPerson('All', ['reports.view'], 'Viewer');
    $stranger = boardPerson('All', ['reports.view'], 'Viewer');
    commitFixtures();
    try {
        $team = $w->team('Supervisors');
        $w->insert('team_members', ['team_id' => $team, 'user_id' => $member->identifier()]);
        $gone = $w->team('Gone');
        DB::connection('pgsql_platform')->table('teams')->where('id', $gone)->update(['deleted_at' => $w->at($w->day(0))]);
        $board = test()->actingAs($owner, 'staff')->postJson('https://localhost/reports/dashboards', ['name' => 'Shared', 'widgets' => [], 'ask' => ['preset' => 'today']])->json('id');
        $status = fn (User $user): int => test()->actingAs($user, 'staff')->get("https://localhost/reports/dashboards/{$board}")->getStatusCode();
        expect([$status($member), $status($stranger)])->toBe([404, 404]);

        test()->actingAs($owner, 'staff');
        foreach ([[], [$gone], [$team, 'nobody'], [(string) Illuminate\Support\Str::uuid7()]] as $teams) {
            test()->putJson("https://localhost/reports/dashboards/{$board}/sharing", ['version' => 1, 'sharing' => 'team', 'team_ids' => $teams])->assertStatus(422)->assertJsonPath('reason', 'teams');
        }
        test()->postJson('https://localhost/reports/dashboards/audience', ['sharing' => 'team', 'team_ids' => [$team], 'widgets' => []])->assertOk()->assertExactJson(['audience' => ['people' => 1, 'shut_out' => 0, 'partly' => 0, 'widgets' => []]]);
        test()->putJson("https://localhost/reports/dashboards/{$board}/sharing", ['version' => 1, 'sharing' => 'team', 'team_ids' => [$team]])->assertOk();
        expect([$status($member), $status($stranger)])->toBe([200, 404]);
        test()->actingAs($member, 'staff')->get('https://localhost/reports/dashboards')->assertInertia(fn ($page) => $page->has('boards', 1)->where('boards.0.mine', false)->where('boards.0.teams', ['Supervisors'])->where('boards.0.shareHealth', null));

        test()->actingAs($owner, 'staff')->putJson("https://localhost/reports/dashboards/{$board}/sharing", ['version' => 2, 'sharing' => 'private'])->assertOk();
        expect([$status($member), $status($stranger)])->toBe([404, 404]);
    } finally {
        cleanupTenants([$tenant->identifier()]);
    }
});

test('a filter on a queue that was deleted is named and counts nothing, never everything (EC-11)', function (): void {
    $tenant = activateTenant(createTenant());
    $w = new ReportWorld($tenant->identifier());
    $boss = grantAllPermissions(User::factory()->create());
    commitFixtures();
    try {
        [$payments, $queue] = $w->department('Payments', 4);
        [, $promotions] = $w->department('Promotions', 4);
        $w->ticket($w->day(0, '09:00:00'), $w->chat($w->customer('One')), ['department_id' => $payments])->waits($w->day(0, '09:00:00'), $queue)->save();
        DB::connection('pgsql_platform')->table('queues')->where('id', $promotions)->update(['deleted_at' => $w->at($w->day(1))]);
        bindTenant($tenant);
        app(Filler::class)->fill();
        app(Projector::class)->drain();
        $card = fn (string $id, array $filters): array => ['id' => $id, 'x' => $id === 'all' ? 0 : 3, 'y' => 0, 'w' => 3, 'h' => 2, 'spec' => ['type' => 'kpi_card', 'metrics' => ['tickets.created'], 'filters' => $filters]];
        $board = test()->actingAs($boss, 'staff')->postJson('https://localhost/reports/dashboards', ['name' => 'Deposits', 'ask' => ['preset' => 'today'], 'widgets' => [$card('all', []), $card('gone', ['queue' => [$promotions]])]])->assertCreated()->json('id');

        $panels = boardNumbers($boss, $board, $w);
        expect($panels['all']['metrics'][0]['total']['value'])->toEqual(1)
            ->and($panels['gone']['state'])->toBe('empty')
            ->and($panels['gone']['metrics'][0]['total']['n'])->toBe(0)
            ->and($panels['gone']['gone'])->toBe([['dimension' => 'queue', 'label' => 'Promotions']]);
        test()->get("https://localhost/reports/dashboards/{$board}")->assertInertia(fn ($page) => $page->where('names.queue.'.$promotions, ['label' => 'Promotions', 'deleted' => true]));
    } finally {
        cleanupTenants([$tenant->identifier()]);
    }
});

test('another company’s board does not exist, whatever is asked of it', function (): void {
    $first = activateTenant(createTenant());
    $owner = grantAllPermissions(User::factory()->create());
    $board = test()->actingAs($owner, 'staff')->postJson('https://localhost/reports/dashboards', ['name' => 'Ours', 'widgets' => [], 'ask' => ['preset' => 'today']])->json('id');
    test()->putJson("https://localhost/reports/dashboards/{$board}/sharing", ['version' => 1, 'sharing' => 'tenant'])->assertOk();

    activateTenant(createTenant());
    $foreign = grantAllPermissions(User::factory()->create());
    test()->actingAs($foreign, 'staff');
    $at = 'https://localhost/reports/dashboards/'.$board;
    test()->get($at)->assertNotFound();
    test()->getJson($at.'/panels')->assertNotFound();
    test()->postJson($at.'/copy')->assertNotFound();
    test()->putJson($at, ['version' => 2, 'name' => 'x', 'widgets' => []])->assertNotFound();
    test()->putJson($at.'/sharing', ['version' => 2, 'sharing' => 'private'])->assertNotFound();
    test()->putJson($at.'/tv', ['version' => 2, 'tv' => []])->assertNotFound();
    test()->deleteJson($at)->assertNotFound();
    test()->postJson('https://localhost/reports/walls', ['dashboard_id' => $board, 'label' => 'x', 'days' => 1])->assertNotFound();
    test()->get('https://localhost/reports/dashboards')->assertInertia(fn ($page) => $page->has('boards', 0));

    bindTenant($first);
    expect(DB::table('report_dashboards')->where('id', $board)->value('version'))->toBe(2);
});
