<?php

declare(strict_types=1);

use App\Domain\Automation\Rules\RuleWriter;
use App\Domain\Inbox\Status\AgentStatus;
use App\Domain\Org\Seeding\OrganizationSeeder;
use App\Domain\Org\Structure\DepartmentWriter;
use App\Domain\Org\Structure\QueueWriter;
use App\Domain\Org\Structure\TeamWriter;
use App\Domain\Routing\Strategies\RoundRobin;
use App\Domain\Routing\Supervision\StrategyPreview;
use App\Models\User;
use App\Support\Settings\SettingsRepository;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| B5-S09 J01–J17 on the server: what the Organization screen can change, and what it says before a ticket arrives.
|--------------------------------------------------------------------------
*/

const ORG_ADMIN_KEYS = ['org.departments.manage', 'org.teams.manage', 'org.queues.manage', 'org.queues.pull_in', 'tickets.view', 'automation.rules.edit', 'automation.rules.activate'];

/** @return array{tenant: App\Models\Tenant, admin: User, payments: string, queue: string} */
function orgAdminScene(): array
{
    $tenant = createTenant();
    app(OrganizationSeeder::class)->seed();
    $payments = (string) DB::table('departments')->where('slug', 'payments')->value('id');
    $queue = (string) DB::table('departments')->where('id', $payments)->value('default_queue_id');
    $admin = ticketActor(ORG_ADMIN_KEYS, 'B5 Organization Admin');

    return ['tenant' => $tenant, 'admin' => $admin, 'payments' => $payments, 'queue' => $queue];
}

/** @param array<string, mixed> $body */
function orgPost(array $scene, string $path, array $body, ?User $as = null): Illuminate\Testing\TestResponse
{
    activateTenant($scene['tenant']);
    $answer = test()->actingAs($as ?? $scene['admin'], 'staff')->postJson('https://localhost/admin/organization/'.$path, $body);
    bindTenant($scene['tenant']);

    return $answer;
}

/** @return array<string, mixed> */
function orgProps(array $scene): array
{
    activateTenant($scene['tenant']);
    $props = test()->actingAs($scene['admin'], 'staff')->get('https://localhost/admin/organization')->assertOk()->viewData('page')['props'];
    bindTenant($scene['tenant']);

    return $props;
}

function orgAgent(string $queue, string $adminId, string $label, string $status, int $open = 0, ?string $lastAssigned = null): string
{
    $agent = ticketActor(['tickets.view'], "B5 {$label}");
    app(QueueWriter::class)->addMember($queue, $agent->identifier(), $adminId);
    if ($status !== 'offline') {
        app(AgentStatus::class)->set($agent, $status);
    }
    DB::table('agent_assignment_stats')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => app(TenantContext::class)->tenantId(), 'user_id' => $agent->identifier(), 'open_assigned' => $open, 'pending_customer_assigned' => 0]);

    return $agent->identifier();
}

function orgAudits(string $key): int
{
    return DB::table('audit_log')->where('action_key', $key)->count();
}

it('makes a department together with its default queue, refuses a slug that is taken, and asks for the right (B5-J01, B5-J03, Doc 11 FR-01)', function (): void {
    $scene = orgAdminScene();
    $made = orgPost($scene, 'departments', ['name' => ['en' => 'Live Betting', 'am' => 'ቀጥታ ውርርድ']])->assertCreated();

    $row = DB::table('departments')->where('id', $made->json('id'))->first();
    $default = DB::table('queues')->where('id', $row->default_queue_id)->first();
    expect($row->slug)->toBe('live-betting')
        ->and(json_decode($row->name, true))->toBe(['am' => 'ቀጥታ ውርርድ', 'en' => 'Live Betting'])
        ->and($default->department_id)->toBe($row->id)
        ->and(DB::table('audit_log')->where('action_key', 'org.department.created')->where('entity_id', $row->id)->where('actor_id', $scene['admin']->identifier())->count())->toBe(1);

    orgPost($scene, 'departments', ['name' => ['en' => 'Live betting']])->assertStatus(422)->assertJson(['refusal_code' => 'department_slug_taken']);
    orgPost($scene, 'departments/'.$row->id, ['slug' => 'payments'])->assertStatus(422)->assertJson(['refusal_code' => 'department_slug_taken']);
    orgPost($scene, 'departments/'.$row->id, ['slug' => 'Not A Slug'])->assertStatus(422)->assertJson(['code' => 'validation_failed']);   // not a redirect the page would take for a yes
    orgPost($scene, 'departments/'.$row->id, ['slug' => 'live', 'description' => 'In play'])->assertOk();
    expect(DB::table('departments')->where('id', $row->id)->value('slug'))->toBe('live');

    $other = ticketActor(['org.queues.manage', 'tickets.view'], 'B5 Queues Only');
    orgPost($scene, 'departments', ['name' => ['en' => 'Nope']], $other)->assertForbidden();
});

it('a name in Amharic is read in Amharic, with the English one where there is no other (B5-L03, B5-J02)', function (): void {
    $scene = orgAdminScene();
    app(DepartmentWriter::class)->update($scene['payments'], ['name' => ['en' => 'Payments', 'am' => 'ክፍያዎች']], $scene['admin']->identifier());
    DB::table('users')->where('id', $scene['admin']->identifier())->update(['locale' => 'am']);
    $scene['admin']->refresh();

    $labels = collect(orgProps($scene)['departments'])->pluck('label', 'slug');
    expect($labels['payments'])->toBe('ክፍያዎች')->and($labels['general'])->not->toBe('');
});

it('makes, renames and deletes a team; two teams never share a name (B5-J04, Doc 11 FR-02)', function (): void {
    $scene = orgAdminScene();
    $id = orgPost($scene, 'teams', ['name' => 'Night shift'])->assertCreated()->json('id');
    orgPost($scene, 'teams', ['name' => 'Night shift'])->assertStatus(422)->assertJson(['refusal_code' => 'team_name_taken']);
    $day = orgPost($scene, 'teams', ['name' => 'Day shift'])->json('id');
    orgPost($scene, 'teams/'.$day, ['name' => 'Night shift'])->assertStatus(422);
    orgPost($scene, 'teams/'.$day, ['name' => 'Morning shift'])->assertOk();
    orgPost($scene, 'teams/'.$id.'/delete', [])->assertOk();

    expect(DB::table('teams')->whereNull('deleted_at')->pluck('name')->all())->toBe(['Morning shift'])
        ->and(orgAudits('org.team.created'))->toBe(2)->and(orgAudits('org.team.updated'))->toBe(1)->and(orgAudits('org.team.deleted'))->toBe(1);
    orgPost($scene, 'teams/'.Str::uuid7(), ['name' => 'X'])->assertNotFound();
});

it('a member of a team carries the role, the departments it reaches and the other teams (B5-J04, Doc 11 §8)', function (): void {
    $scene = orgAdminScene();
    $admin = $scene['admin']->identifier();
    $teams = app(TeamWriter::class);
    [$night, $day] = [$teams->create('Night shift', $admin), $teams->create('Day shift', $admin)];
    app(QueueWriter::class)->addTeam($scene['queue'], $night, $admin);
    $member = ticketActor(['tickets.view'], 'B5 Supervisor');
    $teams->addMember($night, $member->identifier(), $admin);
    $teams->addMember($day, $member->identifier(), $admin);

    $props = orgProps($scene);
    $row = collect($props['teams'])->firstWhere('name', 'Night shift')['members'][0];
    expect($row['role'])->toBe('B5 Supervisor')->and($row['everywhere'])->toBeTrue()
        ->and($row['also_in'])->toBe(['Day shift'])
        ->and(array_column($row['chips'], 'department'))->toBe(['Payments']);
    $inQueue = collect(collect($props['queues'])->firstWhere('id', $scene['queue'])['members'])->firstWhere('user_id', $member->identifier());
    expect($inQueue['via'])->toBe('team')->and($inQueue['team_name'])->toBe('Night shift');
});

it('a team joins a queue and leaves it, and both are written down even while the team is empty (B5-J12, Doc 11 FR-03)', function (): void {
    $scene = orgAdminScene();
    $team = app(TeamWriter::class)->create('Night shift', $scene['admin']->identifier());
    orgPost($scene, "queues/{$scene['queue']}/teams/add", ['team_id' => $team])->assertOk();
    expect(DB::table('queue_teams')->where('queue_id', $scene['queue'])->pluck('team_id')->all())->toBe([$team])
        ->and(orgAudits('org.queue.updated'))->toBe(1);
    orgPost($scene, "queues/{$scene['queue']}/teams/remove", ['team_id' => $team])->assertOk();
    expect(DB::table('queue_teams')->where('queue_id', $scene['queue'])->count())->toBe(0)->and(orgAudits('org.queue.updated'))->toBe(2);
    orgPost($scene, "queues/{$scene['queue']}/teams/add", ['team_id' => (string) Str::uuid7()])->assertNotFound();
});

it('saves the name, strategy, order, matchers and tags of a queue, and refuses what routing would not understand (B5-J05, B5-J09, B5-J12)', function (): void {
    $scene = orgAdminScene();
    $id = orgPost($scene, 'queues', ['department_id' => $scene['payments'], 'name' => 'Withdrawals', 'assignment_strategy' => 'load_based'])->assertCreated()->json('id');
    orgPost($scene, 'queues', ['department_id' => $scene['payments'], 'name' => 'Withdrawals'])->assertStatus(422)->assertJson(['refusal_code' => 'queue_name_taken']);
    $matcher = ['attribute' => 'language', 'requirement' => 'match'];
    orgPost($scene, 'queues/'.$id, ['assignment_strategy' => 'skill_based', 'position' => 0, 'capacity_per_agent' => 3, 'skill_matchers' => [$matcher], 'skill_fallback' => 'wait', 'routing_tags' => ['kyc', 'የመለያ ማረጋገጫ', 'a, "b"']])->assertOk();
    orgPost($scene, 'queues/'.$id, ['skill_matchers' => [['attribute' => 'shoe size', 'requirement' => 'match']]])->assertStatus(422)->assertJson(['refusal_code' => 'queue_matcher_unknown']);

    $row = collect(orgProps($scene)['queues'])->firstWhere('id', $id);
    expect($row['strategy'])->toBe('skill_based')->and($row['capacity_per_agent'])->toBe(3)->and($row['skill_fallback'])->toBe('wait')
        ->and($row['skill_matchers'])->toBe([$matcher])
        ->and($row['routing_tags'])->toBe(['kyc', 'የመለያ ማረጋገጫ', 'a, "b"'])
        ->and(orgAudits('org.queue.reordered'))->toBe(1);
});

it('round robin: the turns start after the pointer, and whoever is passed over stays in the list with the reason (B5-J07, Doc 11 FR-09)', function (): void {
    $scene = orgAdminScene();
    $admin = $scene['admin']->identifier();
    $ids = [
        orgAgent($scene['queue'], $admin, 'One', 'online', 4), orgAgent($scene['queue'], $admin, 'Two', 'online', 5),
        orgAgent($scene['queue'], $admin, 'Three', 'away', 1), orgAgent($scene['queue'], $admin, 'Four', 'online', 1),
    ];
    $states = array_combine($ids, ['next', 'full', 'away', 'next']);
    ksort($states);
    $ring = array_keys($states);
    app(RoundRobin::class)->advance($scene['queue'], $ring[1]);

    $seen = app(StrategyPreview::class)->of($scene['queue'], 'round_robin');
    expect(array_column($seen['lines'], 'user_id'))->toBe([$ring[2], $ring[3], $ring[0], $ring[1]])
        ->and(array_column($seen['lines'], 'state', 'user_id'))->toEqual($states)
        ->and([$seen['members'], $seen['online'], $seen['at_capacity'], count($seen['free'])])->toBe([4, 3, 1, 2]);
    // and the strategy itself names the same person first among those who can take a ticket
    $routable = app(App\Domain\Routing\Eligibility\RoutableAgents::class)->forQueue($scene['queue']);
    $first = collect($seen['lines'])->firstWhere('state', 'next')['user_id'];
    expect(app(RoundRobin::class)->order($scene['queue'], $routable, [])['candidates'][0])->toBe($first);
});

it('load based: the fewest open tickets first, and the tie says what decides (B5-J08, Doc 11 FR-10)', function (): void {
    $scene = orgAdminScene();
    $admin = $scene['admin']->identifier();
    $busy = orgAgent($scene['queue'], $admin, 'Busy', 'online', 4);
    $tied = [orgAgent($scene['queue'], $admin, 'Tied A', 'online', 1), orgAgent($scene['queue'], $admin, 'Tied B', 'online', 1)];
    $full = orgAgent($scene['queue'], $admin, 'Full', 'online', 5);

    $seen = app(StrategyPreview::class)->of($scene['queue'], 'load_based');
    sort($tied);
    expect(array_column($seen['lines'], 'user_id'))->toBe([...$tied, $busy, $full])
        ->and($seen['tie'])->toBe(['count' => 2, 'load' => 1, 'by' => 'id']);

    DB::table('agent_assignment_stats')->where('user_id', $busy)->update(['open_assigned' => 0]);
    expect(app(StrategyPreview::class)->of($scene['queue'], 'load_based')['tie'])->toBeNull();
});

it('skill based: the language that waits and that nobody who is free speaks is named with its tickets (B5-J09, B5-J14, Doc 11 EC-04)', function (): void {
    $scene = orgAdminScene();
    $admin = $scene['admin']->identifier();
    $matchers = [['attribute' => 'language', 'requirement' => 'match']];
    app(QueueWriter::class)->update($scene['queue'], ['assignment_strategy' => 'skill_based', 'skill_matchers' => $matchers, 'skill_fallback' => 'wait'], $admin);
    $agent = orgAgent($scene['queue'], $admin, 'English', 'online');
    DB::table('user_skills')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $scene['tenant']->identifier(), 'user_id' => $agent, 'languages' => '{en}', 'department_ids' => '{}']);
    foreach (['am', 'en'] as $language) {
        [, $conversation] = conversationFixture();
        copilotCustomerMessage($scene['tenant']->identifier(), $conversation, 'Hello', $language);
        DB::table('tickets')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $scene['tenant']->identifier(), 'conversation_id' => $conversation->identifier(), 'customer_id' => $conversation->customer_id,
            'number' => random_int(10_000, 99_999), 'status' => 'open', 'priority' => 'normal', 'source' => 'agent', 'department_id' => $scene['payments'], 'queue_id' => $scene['queue']]);
    }
    $row = collect(orgProps($scene)['queues'])->firstWhere('id', $scene['queue']);
    expect($row['missing'])->toBe([['language' => 'Amharic', 'waiting' => 1]])->and($row['open_tickets'])->toBe(2);

    DB::table('user_skills')->where('user_id', $agent)->update(['languages' => '{en,am}']);
    expect(collect(orgProps($scene)['queues'])->firstWhere('id', $scene['queue'])['missing'])->toBe([]);
});

it('names the running rules that send tickets to a queue, and the ones whose queue is gone (B5-J06, B5-J17, Doc 11 FR-04)', function (): void {
    $scene = orgAdminScene();
    $gone = app(QueueWriter::class)->create($scene['payments'], 'Promotions', $scene['admin']->identifier());
    $rules = app(RuleWriter::class);
    foreach (['Bonus keyword' => $scene['queue'], 'Free spin' => $gone, 'Draft only' => $gone] as $name => $target) {
        $made = $rules->create(['name' => $name, 'trigger' => 'ticket.created', 'actions' => [['type' => 'assign', 'queue_id' => $target]]], $scene['admin']);
        if ($name !== 'Draft only') {
            $rules->activate($made['rule_id'], $made['revision_id'], $scene['admin']);
        }
    }
    $of = fn (string $queue): array => array_column(collect(orgProps($scene)['queues'])->firstWhere('id', $queue)['rules_targeting'], 'name');
    expect($of($scene['queue']))->toBe(['Bonus keyword'])->and($of($gone))->toBe(['Free spin'])->and(orgProps($scene)['brokenRules'])->toBe([]);

    DB::table('queues')->where('id', $gone)->update(['deleted_at' => DB::raw('clock_timestamp()'), 'is_active' => false]);
    expect(array_column(orgProps($scene)['brokenRules'], 'name'))->toBe(['Free spin']);
});

it('a ticket that is assigned meanwhile is not "somebody else changed this queue" (B5-J20)', function (): void {
    $scene = orgAdminScene();
    $seen = DB::table('queues')->where('id', $scene['queue'])->value('updated_at') ?? 'never';   // what the screen sends for a queue nobody has changed yet
    app(RoundRobin::class)->advance($scene['queue'], $scene['admin']->identifier());

    orgPost($scene, 'queues/'.$scene['queue'], ['capacity_per_agent' => 7, 'expected_updated_at' => $seen])->assertOk();
    orgPost($scene, 'queues/'.$scene['queue'], ['capacity_per_agent' => 8, 'expected_updated_at' => $seen])->assertStatus(409)->assertJson(['refusal_code' => 'edit_conflict']);
});

it('the waiting limit on the screen is the one that is set, not the number thirty (B5-J10, N-12)', function (): void {
    $scene = orgAdminScene();
    expect(orgProps($scene)['starvationMinutes'])->toBe(30);
    app(SettingsRepository::class)->set('routing.starvation.minutes', 45);
    expect(orgProps($scene)['starvationMinutes'])->toBe(45);
});

it('a queue that was switched off can be switched on again (B5-J17)', function (): void {
    $scene = orgAdminScene();
    $id = app(QueueWriter::class)->create($scene['payments'], 'Promotions', $scene['admin']->identifier());
    orgPost($scene, "queues/{$id}/deactivate", [])->assertOk();
    orgPost($scene, 'queues/'.$id, ['is_active' => true])->assertOk();
    expect((bool) DB::table('queues')->where('id', $id)->value('is_active'))->toBeTrue();
});

it('every address the parts of the Organization screen knock on is a real one (B5-J21)', function (): void {
    $page = (string) file_get_contents(resource_path('js/Pages/Admin/Org/Organization.vue'));
    preg_match_all('~[`\'"](/(?:admin/organization|inbox/queues)/[^`\'"]+)[`\'"]~', $page, $found);
    $box = (string) file_get_contents(resource_path('js/Components/Org/PullInBox.vue'));
    preg_match_all('~`(/inbox/queues/[^`]+)`~', $box, $more);
    $urls = array_unique([...$found[1], ...$more[1]]);
    expect(count($urls))->toBeGreaterThan(14);
    foreach ($urls as $url) {
        $route = Illuminate\Support\Facades\Route::getRoutes()->match(Illuminate\Http\Request::create('https://localhost'.preg_replace('/\$\{[^}]+\}/', (string) Str::uuid7(), $url), 'POST'));
        expect($route->getName())->toBeString();
    }
});
