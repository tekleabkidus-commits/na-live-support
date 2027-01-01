<?php

declare(strict_types=1);

use App\Domain\Reports\Exports\ExportMaker;
use App\Domain\Reports\Pages\ReportBook;
use App\Domain\Reports\Query\DrillDown;
use App\Domain\Reports\Query\MetricQuery;
use App\Domain\Reports\Query\ReportFilters;
use App\Domain\Reports\Query\ReportViewer;
use App\Domain\Reports\Registry\Dimensions;
use App\Domain\Reports\Registry\Metric;
use App\Domain\Reports\Registry\MetricRegistry;
use App\Domain\Reports\Schedules\ScheduleRunner;
use App\Domain\Reports\Store\Filler;
use App\Models\Role;
use App\Models\User;
use App\Support\Rbac\CapabilityCacheInvalidator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\GoldenScene;

/*
|--------------------------------------------------------------------------
| Doc 15 FR-08, FR-15, SEC-01, US-03, AC-03 — one question, each viewer's own answer
|--------------------------------------------------------------------------
|
| The golden week has two departments. Payments: tickets 1, 2, 6 to 9, and 4 after it was moved. Support: 3, and 4 until then.
| Every answer below was worked out by hand from the lines of GoldenWeek::live(), never read from the program.
|
*/

/** @param list<string> $rights @param array{departments?: list<string>, teams?: list<string>} $in */
function goldenPerson(GoldenScene $scene, string $name, string $scope, array $rights, array $in = []): User
{
    bindTenant($scene->tenant);
    $role = Role::query()->create(['name' => $name, 'color' => 'role-agent', 'permissions' => $rights, 'scopes' => array_fill_keys(['tickets', 'conversations', 'customers', 'reports'], $scope)]);
    $user = User::factory()->create(['name' => $name]);
    goldenRole($user, $role);
    foreach ($in['departments'] ?? [] as $department) {
        $scene->week->world->insert('user_departments', ['user_id' => $user->identifier(), 'department_id' => $department, 'kind' => 'direct']);
    }
    foreach ($in['teams'] ?? [] as $team) {
        $scene->week->world->insert('team_members', ['team_id' => $team, 'user_id' => $user->identifier()]);
    }

    return $user;
}

function goldenRole(User $user, Role $role): void
{
    $user->forceFill(['role_id' => $role->getKey()])->save();
    app(CapabilityCacheInvalidator::class)->forgetUser($user);
}

/** The golden week as the doors ask for it. @param array<string, mixed> $more @return array<string, mixed> */
function goldenAsk(GoldenScene $scene, array $more = []): array
{
    return $more + ['preset' => 'custom', 'from' => $scene->week->world->day(0, ''), 'to' => $scene->week->world->day(6, ''), 'compare' => 'none'];
}

/** What a panel says as its totals, or its state where it says nothing. @return array<string, float|int|null>|string */
function totalsOf(array $panel): array|string
{
    return in_array($panel['state'], ['ok', 'empty'], true) ? array_map(static fn (array $total): float|int|null => $total['value'], array_column($panel['metrics'], 'total', 'key')) : $panel['state'];
}

const EVERY_EYE = ['reports.view', 'reports.export', 'reports.agents.individual', 'tickets.view', 'customers.rg_flag.view', 'reports.dashboards.create'];

it('gives the same page, shared dashboard, file, API and list to each viewer with their own numbers (AC-03, FR-15, FR-18, US-03)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        Storage::fake('media');
        config(['media.disk' => 'media']);
        $week = $scene->week;
        $people = [
            'All' => $scene->boss,
            'Payments' => goldenPerson($scene, 'Payments lead', 'Dept', EVERY_EYE, ['departments' => [$week->payments]]),
            'Support' => goldenPerson($scene, 'Support lead', 'Dept', EVERY_EYE, ['departments' => [$week->support]]),
            'both' => goldenPerson($scene, 'Lead of both', 'Dept', EVERY_EYE, ['departments' => [$week->payments, $week->support]]),
            'team' => goldenPerson($scene, 'Team lead', 'Team', EVERY_EYE, ['teams' => [$week->team]]),
            'nowhere' => goldenPerson($scene, 'Lead of nothing', 'Dept', EVERY_EYE),
        ];
        bindTenant($scene->tenant);
        foreach (['Abeba' => $week->abeba, 'Biruk' => $week->biruk] as $name => $id) { // the two who did the work, each with the scope Own
            $people[$name] = User::query()->findOrFail($id);
            goldenRole($people[$name], Role::query()->create(['name' => 'Own '.$name, 'color' => 'role-agent', 'permissions' => ['reports.view', 'reports.export', 'tickets.view', 'customers.rg_flag.view'], 'scopes' => array_fill_keys(['tickets', 'conversations', 'customers', 'reports'], 'Own')]));
        }

        $two = 148_200; // ticket 2: Monday 17:50 to Wednesday 11:00
        $right = [
            //            solved by people · opened · open on Sunday · SLA kept · mean first reply
            'All' => [4, 8, 4, 80, (300 + 51_600 + 300 + 4200) / 4],
            'Payments' => [3, 6, 4, 75, (300 + 51_600) / 2],
            'Support' => [1, 2, 0, 100, (300 + 4200) / 2],
            'both' => [4, 8, 4, 80, (300 + 51_600 + 300 + 4200) / 4],
            'nowhere' => [0, 0, 0, null, null],
            'Abeba' => [3, 0, 2, 75, (300 + 51_600) / 2], // nobody has a ticket at the moment it is opened
            'Biruk' => [1, 0, 1, 100, (300 + 4200) / 2],
        ];
        $keys = ['agent.resolved', 'tickets.created', 'tickets.backlog', 'sla.attainment', 'tickets.frt.avg'];
        $ask = goldenAsk($scene);

        $widgets = [];
        foreach ($keys as $i => $key) {
            $widgets[] = ['id' => 'w'.$i, 'x' => ($i % 4) * 3, 'y' => intdiv($i, 4) * 3, 'w' => 3, 'h' => 2, 'spec' => ['type' => 'kpi_card', 'metrics' => [$key]]];
        }
        $board = test()->actingAs($scene->boss, 'staff')->postJson('https://localhost/reports/dashboards', ['name' => 'For everybody', 'widgets' => $widgets, 'ask' => $ask])->assertCreated()->json('id');
        test()->putJson("https://localhost/reports/dashboards/{$board}/sharing", ['version' => 1, 'sharing' => 'tenant'])->assertOk();

        foreach ($right as $name => $numbers) {
            $want = array_combine($keys, $numbers);
            $user = $people[$name];
            $page = [];
            foreach (['agent', 'customer', 'team', 'sla'] as $family) {
                foreach (test()->actingAs($user, 'staff')->getJson("https://localhost/reports/{$family}/panels?".http_build_query($ask))->assertOk()->json('panels') as $panel) {
                    $page += is_array($said = totalsOf($panel)) ? $said : [];
                }
            }
            $shared = array_merge(...array_values(array_map(totalsOf(...), test()->getJson("https://localhost/reports/dashboards/{$board}/panels?".http_build_query($ask))->assertOk()->json('panels'))));
            $file = $name === 'nowhere' ? [] : $scene->fileOf(['kind' => 'dashboard', 'key' => $board], $ask, $user); // nothing to see: no file, see below
            bindTenant($scene->tenant);
            $token = $scene->apiKey($user);
            foreach ($want as $key => $number) {
                $number = $number === null ? null : (float) $number;
                expect($shared[$key])->toEqual($number, "{$name}: {$key} on the dashboard");
                if (array_key_exists($key, $page)) {
                    expect($page[$key])->toEqual($number, "{$name}: {$key} on the page");
                }
                $api = $scene->api($token, $key, $ask)->assertOk()->json('metrics.0.total.value');
                expect($api)->toEqual($number, "{$name}: {$key} by API");
                if ($file !== []) {
                    expect((float) $file[$key])->toEqual((float) $number, "{$name}: {$key} in the file");
                }
            }
            // FR-08: the list behind the number is the viewer's too.
            $list = test()->actingAs($user, 'staff')->getJson('https://localhost/reports/data/list?'.http_build_query($ask + ['metric' => 'agent.resolved']))->assertOk()->json();
            bindTenant($scene->tenant);
            expect($list['total'])->toBe($numbers[0], "{$name}: the list")->and(count($list['rows']))->toBe($numbers[0]);
        }

        // The team: everything its two people did, and what waits in no queue of theirs is not in it.
        $team = $scene->viewer($people['team']);
        expect(app(MetricQuery::class)->total('agent.resolved', $scene->range(), ReportFilters::none(), $team)->value)->toBe(4.0)
            ->and(app(MetricQuery::class)->total('tickets.created', $scene->range(), ReportFilters::none(), $team)->value)->toBe(0.0)
            ->and(app(MetricQuery::class)->total('tickets.backlog', $scene->range(), ReportFilters::none(), $team)->value)->toBe(3.0);
    });
});

it('adds the departments up to the company, for every number that can be added (AC-03, T-08)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $payments = $scene->viewer(goldenPerson($scene, 'Payments lead', 'Dept', EVERY_EYE, ['departments' => [$scene->week->payments]]));
        $support = $scene->viewer(goldenPerson($scene, 'Support lead', 'Dept', EVERY_EYE, ['departments' => [$scene->week->support]]));
        bindTenant($scene->tenant);
        $query = app(MetricQuery::class);
        $added = 0;
        foreach (app(MetricRegistry::class)->all() as $metric) {
            if ($metric->live() || $metric->kind !== 'value' || ! in_array($metric->of->op, ['count', 'sum', 'running'], true) || in_array('company_wide', $metric->notes, true) || ! $metric->allows('department')) {
                continue;
            }
            $all = $query->total($metric->key, $scene->range(), ReportFilters::none(), $scene->viewer())->value ?? 0.0;
            $of = [];
            foreach ($query->breakdown($metric->key, $scene->range(), ['department'], ReportFilters::none(), $scene->viewer()) as $row) {
                $of[$row->group['department'] ?? ''] = $row->value;
            }
            $lead = static fn (ReportViewer $viewer): float => $query->total($metric->key, $scene->range(), ReportFilters::none(), $viewer)->value ?? 0.0;
            // the two leads and what belongs to no department make the company; and each lead sees the company's row of theirs
            expect($lead($payments) + $lead($support) + ($of[''] ?? 0.0))->toEqualWithDelta($all, 0.00001, $metric->key)
                ->and($lead($payments))->toEqualWithDelta($of[$scene->week->payments] ?? 0.0, 0.00001, $metric->key)
                ->and($lead($support))->toEqualWithDelta($of[$scene->week->support] ?? 0.0, 0.00001, $metric->key);
            $added += $all > 0 ? 1 : 0;
        }
        expect($added)->toBeGreaterThan(30);
    });
});

it('refuses a number of the whole company to whoever sees a part of it, on every surface (P15-13)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $lead = goldenPerson($scene, 'Payments lead', 'Dept', EVERY_EYE, ['departments' => [$scene->week->payments]]);
        $token = $scene->apiKey($lead);
        $company = array_values(array_filter(app(MetricRegistry::class)->all(), static fn (Metric $metric): bool => in_array('company_wide', $metric->notes, true)));
        expect(count($company))->toBeGreaterThan(25);
        foreach ($company as $i => $metric) {
            $panel = test()->actingAs($lead, 'staff')->postJson('https://localhost/reports/data/panel', ['spec' => ['type' => 'kpi_card', 'metrics' => [$metric->key, ...$metric->companions]], 'ask' => goldenAsk($scene)])->json('panel');
            expect($panel['state'])->toBe('company_only', $metric->key)->and(array_key_exists('metrics', $panel))->toBeFalse();
            test()->getJson('https://localhost/reports/data/list?'.http_build_query(goldenAsk($scene, ['metric' => $metric->key])))->assertStatus(403)->assertJsonPath('reason', 'company_wide');
            $i > 9 || test()->postJson('https://localhost/reports/exports', ['target' => ['kind' => 'list', 'key' => $metric->key], 'format' => 'csv', 'ask' => goldenAsk($scene)])->assertStatus(403)->assertJsonPath('reason', 'company_wide'); // the door takes twenty a minute
        }
        $scene->api($token, $company[0]->key, goldenAsk($scene))->assertStatus(403)->assertJsonPath('reason', 'company_only');
        test()->actingAs($lead, 'staff')->getJson('https://localhost/reports/platform')->assertNotFound();
    });
});

it('shows "as role X" never more than the previewer sees, whatever the role may (FR-15, P15-17)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $week = $scene->week;
        // A lead of Payments who is also in the team: the team worked in Support too, and that is not the lead's to see.
        $lead = goldenPerson($scene, 'Payments lead', 'Dept', ['reports.view', 'reports.dashboards.create'], ['departments' => [$week->payments], 'teams' => [$week->team]]);
        $roles = [];
        foreach (['All', 'Dept', 'Team', 'Own'] as $scope) {
            bindTenant($scene->tenant);
            $roles[$scope] = Role::query()->create(['name' => 'As '.$scope, 'color' => 'role-agent', 'permissions' => EVERY_EYE, 'scopes' => ['reports' => $scope]])->identifier();
        }
        bindTenant($scene->tenant);
        $roles['no reports'] = Role::query()->create(['name' => 'As nobody', 'color' => 'role-agent', 'permissions' => ['tickets.view'], 'scopes' => ['reports' => 'All']])->identifier();
        $see = static function (User $who, ?string $as) use ($scene): array {
            $panels = test()->actingAs($who, 'staff')->postJson('https://localhost/reports/dashboards/preview', ['as' => $as, 'ask' => goldenAsk($scene), 'widgets' => [
                ['id' => 'total', 'x' => 0, 'y' => 0, 'w' => 3, 'h' => 2, 'spec' => ['type' => 'kpi_card', 'metrics' => ['agent.resolved']]],
                ['id' => 'where', 'x' => 3, 'y' => 0, 'w' => 5, 'h' => 5, 'spec' => ['type' => 'table', 'metrics' => ['agent.resolved'], 'by' => ['department']]],
                ['id' => 'who', 'x' => 8, 'y' => 0, 'w' => 4, 'h' => 5, 'spec' => ['type' => 'leaderboard', 'metrics' => ['agent.resolved'], 'by' => ['agent']]],
            ]])->assertOk()->json('panels');

            return [totalsOf($panels['total'])['agent.resolved'] ?? $panels['total']['state'], array_map(static fn (array $row): string => $row['group'][0]['label'].' '.$row['cells']['agent.resolved']['value'], $panels['where']['rows'] ?? []), $panels['who']['state'] === 'empty' ? 'ok' : $panels['who']['state']]; // nobody yet, but no lock
        };
        expect($see($lead, null))->toBe([3, ['Payments 3'], 'restricted'])
            ->and($see($lead, $roles['All']))->toBe([3, ['Payments 3'], 'restricted'])  // a role that may more lends nothing
            ->and($see($lead, $roles['Dept']))->toBe([3, ['Payments 3'], 'restricted'])
            ->and($see($lead, $roles['Team']))->toBe([3, ['Payments 3'], 'restricted']) // not 4: ticket 3 was solved in Support
            ->and($see($lead, $roles['Own']))->toBe([0, [], 'ok'])                      // their own work: none
            ->and($see($lead, $roles['no reports']))->toBe(['no_scope', [], 'no_scope']);
        // The same roles for somebody who sees everything: now the roles are what limits.
        bindTenant($scene->tenant);
        $scene->week->world->insert('team_members', ['team_id' => $week->team, 'user_id' => $scene->boss->identifier()]);
        expect($see($scene->boss, $roles['All']))->toBe([4, ['Payments 3', 'Support 1'], 'ok'])
            ->and($see($scene->boss, $roles['Team']))->toBe([4, ['Payments 3', 'Support 1'], 'ok'])
            ->and($see($scene->boss, $roles['Dept']))->toBe([0, [], 'ok']);             // the boss is in no department
    });
});

it('never tells a department lead that the other department exists: not in choices, rows, chips, lists, files or the API (AC-03, SEC-05, EC-11)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        Storage::fake('media');
        config(['media.disk' => 'media']);
        $week = $scene->week;
        $hidden = 'Hiddenhall';
        $platform = DB::connection('pgsql_platform');
        // A third department with one ticket, solved by Biruk, who was in a team of its own there.
        [$place, $queue] = $week->world->department($hidden, 4);
        $platform->table('queues')->where('id', $queue)->update(['name' => $hidden.' queue']);
        $other = $week->world->team($hidden.' team');
        $week->world->membership($other, $week->biruk, $week->world->day(3), $week->world->day(4));
        $chat = $week->world->chat($week->world->customer($hidden.' customer'), 'telegram', $week->bot);
        $week->world->message($week->world->day(3, '10:00:00'), $chat, 'customer');
        $week->world->ticket($week->world->day(3, '10:00:00'), $chat, ['department_id' => $place, 'tags' => [$hidden], 'subject' => $hidden])
            ->waits($week->world->day(3, '10:00:00'), $queue)->assigned($week->world->day(3, '10:01:00'), $week->biruk)->reply($week->world->day(3, '10:02:00'), $week->biruk)->resolved($week->world->day(3, '10:03:00'), $week->biruk)->save();
        app(Filler::class)->fill();
        $scene->count();
        $lead = goldenPerson($scene, 'Payments lead', 'Dept', [...EVERY_EYE, 'reports.schedule'], ['departments' => [$week->payments]]);
        $asked = goldenAsk($scene, ['filters' => ['queue' => [$queue]]]);

        $seen = [];
        $look = static function (string $what, string $path) use (&$seen, $lead): mixed {
            $answer = test()->actingAs($lead, 'staff')->getJson('https://localhost/reports/'.$path);
            $seen[$what] = (string) $answer->getContent();

            return $answer->json();
        };
        // every list a filter can be chosen from
        foreach ([...array_keys(Dimensions::COLUMNS), ...array_keys(Dimensions::FAMILY)] as $dimension) {
            $look('choices of '.$dimension, 'data/choices/'.$dimension);
        }
        $offered = static fn (string $dimension): array => array_column($look('choices of '.$dimension, 'data/choices/'.$dimension)['choices'], 'label');
        expect($offered('department'))->toBe(['Payments'])->and($offered('queue'))->toBe(['No queue', 'Payments', 'Support'])->and($offered('tag'))->toBe(['No tag', 'vip'])->and($offered('team'))->toBe(['No team', 'Golden team'])
            ->and($offered('agent'))->toBe(['Nobody', 'Abeba Golden', 'Biruk Golden']); // Biruk holds ticket 4: moved to Payments, out of the queue Support

        // every panel of every report, plain and filtered by the queue they may not know
        foreach (array_diff(ReportBook::families(), ['platform']) as $family) {
            $look($family, $family.'/panels?'.http_build_query(goldenAsk($scene)));
            foreach ($look($family.' filtered', $family.'/panels?'.http_build_query($asked))['panels'] as $panel) {
                $said = totalsOf($panel);
                expect(is_array($said) ? array_filter($said) : [])->toBe([], $family); // nothing of theirs is in that queue
                expect(array_column($panel['gone'] ?? [], 'label'))->toBe([]);
            }
        }
        $names = ['the queue' => $queue, 'one that never existed' => (string) Str::uuid7()];
        $chips = [];
        foreach (['queue' => $queue, 'department' => $place, 'team' => $other] as $dimension => $id) {
            foreach ([$id, (string) Str::uuid7()] as $one) {
                $chip = $look("chip {$dimension} {$one}", 'data/list?'.http_build_query(goldenAsk($scene, ['metric' => 'agent.resolved', 'filters' => [$dimension => [$one]]])))['chosen'][0];
                $chips[] = [$chip['label'], $chip['deleted']];
            }
        }
        expect(array_values(array_unique($chips, SORT_REGULAR)))->toBe([['Outside what you can see', false]]); // hidden and unknown look alike (C-10)

        foreach (Route::getRoutes() as $route) {
            $route->flushController(); // as the real server does after each request (Octane): nothing remembers the name of a minute ago
        }
        // the same after the queue was deleted: "gone" is said to those only who knew it
        $platform->table('queues')->where('id', $queue)->update(['deleted_at' => $week->world->at($week->world->day(8))]);
        $gone = $look('gone', 'team/panels?'.http_build_query($asked));
        expect(array_merge(...array_map(static fn (array $panel): array => $panel['gone'] ?? [], array_values($gone['panels']))))->toBe([]);
        $told = test()->actingAs($scene->boss, 'staff')->getJson('https://localhost/reports/team/panels?'.http_build_query($asked))->json('panels');
        expect(array_merge(...array_map(static fn (array $panel): array => array_column($panel['gone'] ?? [], 'label'), array_values($told))))->toContain($hidden.' queue');

        // the lists behind numbers, the page itself, a dashboard that somebody else filtered by it, a schedule, a file, the API
        foreach (['tickets.transferred', 'tickets.backlog', 'agent.handled', 'queue.volume_in', 'telegram.messages_in'] as $key) {
            $look('list '.$key, 'data/list?'.http_build_query(goldenAsk($scene, ['metric' => $key])));
        }
        $board = test()->actingAs($scene->boss, 'staff')->postJson('https://localhost/reports/dashboards', ['name' => 'Shared', 'ask' => goldenAsk($scene), 'widgets' => [
            ['id' => 'a', 'x' => 0, 'y' => 0, 'w' => 3, 'h' => 2, 'spec' => ['type' => 'kpi_card', 'metrics' => ['agent.resolved'], 'filters' => ['department' => [$place]]]],
        ]])->assertCreated()->json('id');
        test()->putJson("https://localhost/reports/dashboards/{$board}/sharing", ['version' => 1, 'sharing' => 'tenant'])->assertOk();
        test()->actingAs($scene->boss, 'staff')->postJson('https://localhost/reports/schedules', ['name' => 'Weekly', 'target' => ['kind' => 'report', 'key' => 'team'], 'ask' => ['preset' => 'last_7_days', 'filters' => ['department' => [$place]]], 'format' => 'csv', 'cadence' => 'daily', 'time' => '08:00', 'recipients' => ['users' => [$scene->boss->identifier()]]])->assertCreated();
        expect(totalsOf($look('board', "dashboards/{$board}/panels?".http_build_query(goldenAsk($scene)))['panels']['a']))->toBe(['agent.resolved' => 0]);
        $seen['board page'] = (string) test()->actingAs($lead, 'staff')->get("https://localhost/reports/dashboards/{$board}")->assertOk()->getContent();
        $seen['report page'] = (string) test()->get('https://localhost/reports/team?'.http_build_query($asked))->assertOk()->getContent();
        $filters = $look('schedules', 'schedules/list')['schedules'][0];
        $token = $scene->apiKey($lead);
        $seen['api'] = (string) $scene->api($token, 'agent.resolved', goldenAsk($scene, ['by' => 'department']))->assertOk()->getContent();
        bindTenant($scene->tenant);
        $scene->fileOf(['kind' => 'report', 'key' => 'team'], $asked, $lead);
        foreach (Storage::disk('media')->allFiles() as $path) {
            $seen['file '.$path] = (string) Storage::disk('media')->get($path);
        }
        expect(array_filter($seen, static fn (string $answer): bool => str_contains($answer, $hidden)))->toBe([]);

        // The scope of a schedule is said to whoever looks after schedules, because the file is made with those eyes (B5-I09).
        expect($filters['scope'])->toContain('all departments')->and(array_column($filters['chosen'] ?? [], 'label'))->toBe(['Outside what you can see']);
    });
});

it('gives a team lead no row for a team they are not in, though a colleague is in both (AC-03)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $week = $scene->week;
        $second = $week->world->team('Second team');
        $week->world->membership($second, $week->abeba, $week->world->day(-30));
        app(Filler::class)->fill();
        $scene->count();
        $lead = $scene->viewer(goldenPerson($scene, 'Team lead', 'Team', EVERY_EYE, ['teams' => [$week->team]]));
        bindTenant($scene->tenant);
        $rows = static function (ReportViewer $viewer) use ($scene): array {
            $out = [];
            foreach (app(MetricQuery::class)->breakdown('agent.resolved', $scene->range(), ['team'], ReportFilters::none(), $viewer) as $row) {
                $out[$row->group['team'] ?? ''] = $row->value;
            }

            return $out;
        };
        expect($rows($scene->viewer()))->toEqual([$week->team => 4.0, $second => 3.0])->and($rows($lead))->toEqual([$week->team => 4.0]);
        $names = test()->actingAs(User::query()->where('name', 'Team lead')->firstOrFail(), 'staff')->getJson('https://localhost/reports/data/choices/team')->json('choices');
        expect(array_column($names, 'label'))->toBe(['Golden team']);
    });
});

it('opens in a list only what the inbox would open for this person (FR-08, SEC-05, P15-14)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $week = $scene->week;
        $mixed = static function (string $name, string $tickets, array $rights) use ($scene): User {
            bindTenant($scene->tenant);
            $user = User::factory()->create(['name' => $name]);
            goldenRole($user, Role::query()->create(['name' => $name, 'color' => 'role-agent', 'permissions' => $rights, 'scopes' => ['reports' => 'All', 'tickets' => $tickets, 'conversations' => $tickets, 'customers' => $tickets]]));

            return $user;
        };
        $lines = static function (User $user, string $metric) use ($scene): array {
            bindTenant($scene->tenant);
            $viewer = ReportViewer::of($user);

            return app(DrillDown::class)->page($metric, 'value', $scene->range(), ReportFilters::none(), $viewer, $user, 'en')['rows'];
        };
        // Sees every number, but may open no ticket at all: the lines stay, or the count would lie, and say where, not whose.
        $analyst = $mixed('Analyst', 'All', ['reports.view']);
        $closed = $lines($analyst, 'agent.resolved');
        expect($closed)->toHaveCount(4)->and(array_column($closed, 'hidden'))->toBe([true, true, true, true])->and(array_filter(array_column($closed, 'ticket')))->toBe([])
            ->and(array_count_values(array_column($closed, 'department')))->toEqualCanonicalizing(['Payments' => 3, 'Support' => 1]);
        expect(array_filter(array_column($lines($analyst, 'telegram.messages_in'), 'chat')))->toBe([])
            ->and((string) json_encode($lines($analyst, 'telegram.messages_in')))->not->toContain('Fixture');

        // All numbers, own tickets only.
        $narrow = $mixed('Own tickets', 'Own', ['reports.view', 'tickets.view']);
        DB::connection('pgsql_platform')->table('tickets')->where('id', $week->tickets['one']->id)->update(['assignee_id' => $narrow->identifier()]);
        $some = $lines($narrow, 'agent.resolved');
        expect(array_values(array_filter(array_map(static fn (array $row): ?string => $row['ticket']['id'] ?? null, $some))))->toBe([$week->tickets['one']->id])
            ->and(count(array_filter($some, static fn (array $row): bool => $row['hidden'])))->toBe(3);
        $chats = array_values(array_unique(array_filter(array_map(static fn (array $row): ?string => $row['chat']['id'] ?? null, $lines($narrow, 'telegram.messages_in')))));
        expect($chats)->toBe([$week->chats['one']]);

        // Every ticket: a chat the AI settled alone names its customer, but it has no page in the inbox and so no link.
        $solved = $lines($scene->boss, 'ai.contacts');
        $open = array_column(array_filter(array_column($solved, 'chat')), 'open', 'id');
        expect($open[$week->chats['eight']])->toBeFalse()->and($open[$week->chats['three']])->toBeTrue()->and((string) json_encode($solved))->toContain('Fixture Eight');
    });
});

it('keeps a standing order to what its owner saw when it was saved: more rights add nothing, other rights stop it (FR-17, SEC-03, AC-03)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        Storage::fake('media');
        config(['media.disk' => 'media']);
        $week = $scene->week;
        $order = static function (User $owner) use ($scene): string {
            $id = test()->actingAs($owner, 'staff')->postJson('https://localhost/reports/schedules', ['name' => 'Every morning', 'target' => ['kind' => 'report', 'key' => 'customer'], 'ask' => ['preset' => 'last_90_days'], 'format' => 'csv', 'cadence' => 'daily', 'time' => '08:00', 'recipients' => ['users' => [$owner->identifier()], 'roles' => []]])->assertCreated()->json('id');
            bindTenant($scene->tenant);

            return $id;
        };
        $due = static function (string $id): object {
            DB::table('report_schedules')->where('id', $id)->update(['next_run_at' => DB::raw("date_trunc('minute', clock_timestamp()) - interval '1 minute'")]);
            app(ScheduleRunner::class)->run();

            return (object) ['state' => DB::table('report_schedules')->where('id', $id)->value('state'), 'why' => DB::table('report_schedules')->where('id', $id)->value('paused_reason'), 'export' => DB::table('report_exports')->where('schedule_id', $id)->value('id')];
        };
        $rights = [...EVERY_EYE, 'reports.schedule'];
        $all = static fn (): Role => Role::query()->create(['name' => 'Raised '.Str::random(4), 'color' => 'role-agent', 'permissions' => $rights, 'scopes' => array_fill_keys(['tickets', 'conversations', 'customers', 'reports'], 'All')]);

        // The lead of Support becomes the head of everything. The order still brings the two tickets of Support, not all eight.
        $raised = goldenPerson($scene, 'Raised', 'Dept', $rights, ['departments' => [$week->support]]);
        $id = $order($raised);
        goldenRole($raised, $all());
        $run = $due($id);
        expect($run->state)->toBe('active')->and($run->export)->toBeString();
        app(ExportMaker::class)->run($run->export);
        expect($scene->numbersIn($run->export)['tickets.created'])->toBe('2')
            ->and($scene->fileOf(['kind' => 'report', 'key' => 'customer'], ['preset' => 'last_90_days'], $raised)['tickets.created'])->toBe('8');

        // Moved to the other department, narrowed to a team, or without any department: the order stops and sends nothing.
        foreach ([
            'moved' => static function (User $user) use ($scene, $week): void {
                DB::connection('pgsql_platform')->table('user_departments')->where('user_id', $user->identifier())->delete();
                $scene->week->world->insert('user_departments', ['user_id' => $user->identifier(), 'department_id' => $week->payments, 'kind' => 'direct']);
            },
            'left' => static fn (User $user) => DB::connection('pgsql_platform')->table('user_departments')->where('user_id', $user->identifier())->delete(),
            'a team only' => static fn (User $user) => goldenRole($user, tap($all(), static fn (Role $role) => $role->forceFill(['scopes' => array_fill_keys(['tickets', 'conversations', 'customers', 'reports'], 'Team')])->save())),
        ] as $case => $change) {
            $lead = goldenPerson($scene, 'Lead '.$case, 'Dept', $rights, ['departments' => [$week->support]]);
            $id = $order($lead);
            commitFixtures();
            $change($lead);
            app(CapabilityCacheInvalidator::class)->forgetUser($lead);
            $run = $due($id);
            expect([$run->state, $run->why, $run->export])->toBe(['paused', 'owner_scope', null], $case);
        }
    });
});
