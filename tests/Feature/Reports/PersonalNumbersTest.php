<?php

declare(strict_types=1);

use App\Domain\Reports\Exports\ExportMaker;
use App\Domain\Reports\Exports\ExportStore;
use App\Domain\Reports\Exports\ExportTarget;
use App\Domain\Reports\Pages\ReportBook;
use App\Domain\Reports\Query\MetricQuery;
use App\Domain\Reports\Query\MetricRefused;
use App\Domain\Reports\Query\ReportAsk;
use App\Domain\Reports\Query\ReportFilters;
use App\Domain\Reports\Query\ReportViewer;
use App\Domain\Reports\Registry\MetricRegistry;
use App\Models\Role;
use App\Models\User;
use App\Support\Rbac\CapabilityCacheInvalidator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\GoldenScene;

/*
|--------------------------------------------------------------------------
| Doc 15 BR-04, FR-14, SEC-02, T-08, US-05, AC-04 — one right for people's own figures, the same on every surface
|--------------------------------------------------------------------------
|
| Reports, dashboards, leaderboards, drill-downs, exports, the API and walls are asked by somebody who may see the whole
| company but no single person. Nowhere may a name, an account id or a person's number come back; the same questions asked
| with the right do bring them, so an empty answer is no proof by accident.
|
*/

/** @param list<string> $rights */
function personalEye(GoldenScene $scene, string $name, array $rights, string $scope = 'All'): User
{
    bindTenant($scene->tenant);
    $role = Role::query()->create(['name' => $name, 'color' => 'role-agent', 'permissions' => $rights, 'scopes' => array_fill_keys(['tickets', 'conversations', 'customers', 'reports'], $scope)]);
    $user = User::factory()->create(['name' => $name]);
    $user->forceFill(['role_id' => $role->getKey()])->save();
    app(CapabilityCacheInvalidator::class)->forgetUser($user);

    return $user;
}

const ALMOST_ALL = ['reports.view', 'reports.export', 'reports.schedule', 'reports.dashboards.create', 'reports.supervisor.live', 'tickets.view', 'customers.rg_flag.view'];

/** @return array<string, mixed> */
function personalAsk(GoldenScene $scene, array $more = []): array
{
    return $more + ['preset' => 'custom', 'from' => $scene->week->world->day(0, ''), 'to' => $scene->week->world->day(6, ''), 'compare' => 'none'];
}

/** Every way a panel can be about single people. @return array<string, array<string, mixed>> */
function personalPanels(string $agent): array
{
    return [
        'leaderboard' => ['type' => 'leaderboard', 'metrics' => ['agent.resolved', 'csat.human.avg'], 'by' => ['agent']],
        'table' => ['type' => 'table', 'metrics' => ['agent.handled'], 'by' => ['queue', 'agent']],
        'bar' => ['type' => 'bar', 'metrics' => ['agent.resolved'], 'by' => ['agent']],
        'pie' => ['type' => 'pie', 'metrics' => ['agent.resolved'], 'by' => ['agent']],
        'lines' => ['type' => 'line', 'metrics' => ['agent.resolved'], 'by' => ['agent']],
        'one person by filter' => ['type' => 'kpi_card', 'metrics' => ['agent.resolved'], 'filters' => ['agent' => [$agent]]],
        'hours of one person' => ['type' => 'heatmap', 'metrics' => ['agent.resolved'], 'filters' => ['agent' => [$agent]]],
        'a number that is always personal' => ['type' => 'kpi_card', 'metrics' => ['agent.active_time']],
        'the other one' => ['type' => 'line', 'metrics' => ['agent.tickets_per_active_hour']],
    ];
}

it('shows no single person on any of the seven surfaces without the right, and the same questions do with it (AC-04, BR-04, SEC-02)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        Storage::fake('media');
        config(['media.disk' => 'media']);
        $eye = personalEye($scene, 'Almost everything', ALMOST_ALL);
        $people = ['Abeba Golden', 'Biruk Golden', $scene->week->abeba, $scene->week->biruk];
        $ask = personalAsk($scene);
        $agent = $scene->week->abeba;
        $widgets = [];
        foreach (array_values(personalPanels($agent)) as $i => $spec) {
            $widgets[] = ['id' => 'w'.$i, 'x' => ($i % 2) * 6, 'y' => intdiv($i, 2) * 5, 'w' => 6, 'h' => 5, 'spec' => $spec];
        }
        $board = test()->actingAs($scene->boss, 'staff')->postJson('https://localhost/reports/dashboards', ['name' => 'Ranking', 'ask' => $ask, 'widgets' => $widgets])->assertCreated()->json('id');
        test()->putJson("https://localhost/reports/dashboards/{$board}/sharing", ['version' => 1, 'sharing' => 'tenant'])->assertOk();

        /** @return array<string, string> surface → everything it said */
        $surfaces = function (User $user) use ($scene, $ask, $agent, $board, $widgets): array {
            $said = [];
            $get = static fn (string $path): string => (string) test()->actingAs($user, 'staff')->getJson('https://localhost/reports/'.$path)->getContent();
            foreach (ReportBook::families() as $family) { // 1 · report pages
                $said['report '.$family] = $get($family.'/panels?'.http_build_query($ask));
                $said['report '.$family.' of one person'] = $get($family.'/panels?'.http_build_query($ask + ['filters' => ['agent' => [$agent]]]));
            }
            $said['dashboard'] = $get("dashboards/{$board}/panels?".http_build_query($ask)); // 2, 3 · dashboards and leaderboards
            $said['preview'] = (string) test()->postJson('https://localhost/reports/dashboards/preview', ['ask' => $ask, 'widgets' => $widgets])->getContent();
            foreach (personalPanels($agent) as $name => $spec) {
                $said['panel '.$name] = (string) test()->postJson('https://localhost/reports/data/panel', ['ask' => $ask, 'spec' => $spec])->getContent();
            }
            foreach (['agent.handled', 'agent.resolved', 'tickets.backlog', 'agent.active_time', 'telegram.messages_out', 'csat.human.count'] as $key) { // 4 · lists
                $said['list '.$key] = $get('data/list?'.http_build_query($ask + ['metric' => $key]));
                $said['list of one person '.$key] = $get('data/list?'.http_build_query($ask + ['metric' => $key, 'filters' => ['agent' => [$agent]]]));
            }
            $said['choices'] = $get('data/choices/agent');
            bindTenant($scene->tenant);
            foreach ([['report', 'agent'], ['dashboard', $board], ['list', 'agent.handled']] as [$kind, $key]) { // 5 · files
                foreach (['csv', 'xlsx'] as $format) {
                    $store = app(ExportStore::class);
                    $id = $store->request($user, ExportTarget::from(['kind' => $kind, 'key' => $key]), $format, ReportAsk::from($ask), ReportViewer::of($user), 'en');
                    app(ExportMaker::class)->run($id);
                    $row = $store->find($id);
                    expect($row?->state)->toBe('done', "{$kind} {$format}");
                    $bytes = (string) Storage::disk('media')->get((string) $row?->path);
                    if ($format === 'xlsx') {
                        file_put_contents($file = (string) tempnam(sys_get_temp_dir(), 'gate-test-'), $bytes);
                        $zip = new ZipArchive;
                        $zip->open($file);
                        $bytes = '';
                        for ($i = 0; $i < $zip->numFiles; $i++) {
                            $bytes .= $zip->getFromIndex($i);
                        }
                        $zip->close();
                        unlink($file);
                    }
                    $said["file {$kind} {$format}"] = $bytes;
                }
            }
            $token = $scene->apiKey($user); // 6 · the API
            foreach ([['agent.resolved', ['by' => 'agent']], ['agent.resolved', ['filters' => ['agent' => [$agent]]]], ['agent.active_time', []], ['agent.resolved', ['by' => 'team,agent']]] as $i => [$key, $more]) {
                $said['api '.$i] = (string) $scene->api($token, $key, $ask + $more)->getContent();
            }
            bindTenant($scene->tenant);

            return $said;
        };
        $names = static fn (string $said): bool => array_filter($people, static fn (string $one): bool => str_contains($said, $one)) !== [];

        $with = array_keys(array_filter($surfaces($scene->boss), $names));
        $without = $surfaces($eye);
        // The question itself may come back (the address asked for one account); the answer may not.
        $without = array_map(static fn (string $said): string => preg_replace('/"filters":\{"agent":\["[0-9a-f-]{36}"\]\}|"id":"'.$agent.'","label":"A person"/', '', $said) ?? '', $without);
        expect(array_keys(array_filter($without, $names)))->toBe([]);
        expect($with)->toContain('report agent', 'dashboard', 'preview', 'panel leaderboard', 'panel lines', 'panel table', 'panel pie', 'list agent.handled', 'choices', 'file report csv', 'file dashboard xlsx', 'file list csv', 'api 0', 'api 3');

        // Said openly and whole: each such panel is a lock, with no row, head, total or count behind it (FR-14 "never partial data").
        foreach (json_decode($without['dashboard'], true)['panels'] as $panel) {
            expect($panel['state'])->toBe('restricted')->and(array_intersect(['rows', 'metrics', 'series', 'cells', 'count', 'more', 'rest', 'buckets'], array_keys($panel)))->toBe([]);
        }
        foreach (['api 0', 'api 1', 'api 2', 'api 3'] as $key) {
            expect(json_decode($without[$key], true))->toMatchArray(['status' => 403, 'code' => 'forbidden', 'reason' => 'restricted']);
        }
        expect(json_decode($without['list agent.active_time'], true))->toMatchArray(['status' => 403, 'reason' => 'individual_metrics'])
            ->and(json_decode($without['list of one person agent.handled'], true))->toMatchArray(['status' => 403, 'reason' => 'individual_metrics'])
            ->and(json_decode($without['choices'], true)['choices'])->toBe([]);
        // SEC-02, B5-F15: the list stays, without the column.
        $list = json_decode($without['list agent.handled'], true);
        expect($list['total'])->toBe(4)->and($list['agents'])->toBeFalse();
        foreach ($list['rows'] as $row) {
            expect(array_key_exists('agent', $row))->toBeFalse();
        }

        // 7 · the wall: its maker has the right, whoever walks past has not (US-05).
        $wall = test()->actingAs($scene->boss, 'staff')->postJson('https://localhost/reports/walls', ['dashboard_id' => $board, 'label' => 'Lobby', 'days' => 1])->assertCreated()->json('url');
        app('auth')->forgetGuards();
        for ($page = 0, $shown = []; $page < 9; $page++) {
            $answer = test()->getJson($wall.'/numbers?page='.$page)->assertOk();
            expect($names((string) $answer->getContent()))->toBeFalse();
            $shown += $answer->json('panels');
        }
        expect($shown)->not->toBe([])->and(array_unique(array_column($shown, 'state')))->toBe(['restricted']);
    });
});

it('asks for the right at one place, for every number that can be cut by person (BR-04, T-08)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $eye = $scene->viewer(personalEye($scene, 'Almost everything', ALMOST_ALL));
        $query = app(MetricQuery::class);
        $reason = static function (callable $ask): ?string {
            try {
                $ask();
            } catch (MetricRefused $e) {
                return $e->reason;
            }

            return null;
        };
        $asked = 0;
        foreach (app(MetricRegistry::class)->all() as $metric) {
            if ($metric->live()) {
                continue;
            }
            $one = ReportFilters::from(['agent' => [$scene->week->abeba]]);
            if ($metric->privacy === 'per_agent') {
                expect($reason(fn () => $query->total($metric->key, $scene->range(), ReportFilters::none(), $eye)))->toBe(MetricRefused::PEOPLE, $metric->key);
            }
            if ($metric->allows('agent')) {
                $asked++;
                expect($reason(fn () => $query->breakdown($metric->key, $scene->range(), ['agent'], ReportFilters::none(), $eye)))->toBe(MetricRefused::PEOPLE, $metric->key)
                    ->and($reason(fn () => $query->total($metric->key, $scene->range(), $one, $eye)))->toBe(MetricRefused::PEOPLE, $metric->key)
                    ->and($reason(fn () => $query->series($metric->key, $scene->range(), 'day', $one, $eye)))->toBe(MetricRefused::PEOPLE, $metric->key)
                    ->and($reason(fn () => $query->breakdown($metric->key, $scene->range(), ['agent'], ReportFilters::none(), $scene->viewer())))->toBeNull($metric->key);
            } else {
                expect($reason(fn () => $query->breakdown($metric->key, $scene->range(), ['agent'], ReportFilters::none(), $scene->viewer())))->toBe(MetricRefused::DIMENSION, $metric->key); // nobody gets names from it
            }
        }
        expect($asked)->toBeGreaterThan(40);
    });
});

it('lets somebody with the scope Own read their own figures and nobody else’s (BR-04)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        bindTenant($scene->tenant);
        $abeba = User::query()->findOrFail($scene->week->abeba);
        $abeba->forceFill(['role_id' => Role::query()->create(['name' => 'Agent', 'color' => 'role-agent', 'permissions' => ['reports.view', 'tickets.view'], 'scopes' => array_fill_keys(['tickets', 'conversations', 'customers', 'reports'], 'Own')])->getKey()])->save();
        app(CapabilityCacheInvalidator::class)->forgetUser($abeba);
        $panel = static fn (array $spec): array => test()->actingAs($abeba, 'staff')->postJson('https://localhost/reports/data/panel', ['ask' => personalAsk($scene), 'spec' => $spec])->assertOk()->json('panel');

        $board = $panel(personalPanels($abeba->identifier())['leaderboard']);
        expect(array_map(static fn (array $row): array => [$row['group'][0]['label'], $row['cells']['agent.resolved']['value']], $board['rows']))->toEqual([['Abeba Golden', 3]])
            ->and($panel(personalPanels($abeba->identifier())['a number that is always personal'])['state'])->toBe('ok')
            ->and($panel(personalPanels($scene->week->biruk)['one person by filter'])['state'])->toBe('restricted')
            ->and($panel(['filters' => ['agent' => [$abeba->identifier(), $scene->week->biruk]]] + personalPanels('')['bar'])['state'])->toBe('restricted');
        $list = test()->getJson('https://localhost/reports/data/list?'.http_build_query(personalAsk($scene, ['metric' => 'agent.handled'])))->json('rows');
        expect(array_values(array_unique(array_column($list, 'agent'))))->toBe(['Abeba Golden'])->and($list)->toHaveCount(2);
    });
});

it('names nobody in the list of schedules to whoever may not see people, though the schedule is about one (BR-04, FR-17)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        test()->actingAs($scene->boss, 'staff')->postJson('https://localhost/reports/schedules', ['name' => 'Her week', 'target' => ['kind' => 'report', 'key' => 'agent'], 'ask' => ['preset' => 'last_7_days', 'filters' => ['agent' => [$scene->week->abeba]]], 'format' => 'csv', 'cadence' => 'daily', 'time' => '08:00', 'recipients' => ['users' => [$scene->boss->identifier()]]])->assertCreated();
        expect((string) test()->getJson('https://localhost/reports/schedules/list')->getContent())->toContain('Abeba Golden');
        $eye = personalEye($scene, 'Almost everything', ALMOST_ALL);
        $seen = (string) test()->actingAs($eye, 'staff')->getJson('https://localhost/reports/schedules/list')->assertOk()->getContent();
        expect($seen)->toContain('Her week')->toContain('A person')->not->toContain('Abeba Golden');

        // And a schedule of that person's own says what it will leave out: the file is made with their eyes (FR-17).
        test()->postJson('https://localhost/reports/schedules', ['name' => 'Mine', 'target' => ['kind' => 'report', 'key' => 'agent'], 'ask' => ['preset' => 'last_7_days'], 'format' => 'csv', 'cadence' => 'daily', 'time' => '08:00', 'recipients' => ['users' => [$eye->identifier()]]])->assertCreated();
        bindTenant($scene->tenant);
        expect(json_decode((string) DB::table('report_schedules')->where('name', 'Mine')->value('owner_scope'), true)['people'])->toBeFalse();
    });
});

it('keeps the digest and the anomalies for the supervisor’s right, and empty for everybody else (FR-09)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $hourAgo = now($scene->week->world->zone)->subHour()->format('Y-m-d H:i:s');
        $scene->week->world->decision($hourAgo, $scene->week->chats['one'], 'supervisor', 'daily_digest', 'daily_digest', ['response_payload' => ['recipient_id' => $scene->boss->identifier(), 'bullets' => ['- Abeba Golden solved three'], 'source' => 'template']]);
        expect(test()->actingAs($scene->boss, 'staff')->getJson('https://localhost/reports/data/feed')->assertOk()->json('digest.bullets'))->toBe(['Abeba Golden solved three']);
        // A digest is written for one person and read by that person only.
        expect(test()->actingAs(personalEye($scene, 'Another supervisor', ALMOST_ALL), 'staff')->getJson('https://localhost/reports/data/feed')->json('digest'))->toBeNull()
            ->and(test()->actingAs(personalEye($scene, 'No supervisor', ['reports.view']), 'staff')->getJson('https://localhost/reports/data/feed')->assertOk()->json())->toBe(['digest' => null, 'anomalies' => []]);
    });
});
