<?php

declare(strict_types=1);

use App\Domain\Reports\Exports\ExportMaker;
use App\Models\Role;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\GoldenScene;

/*
|--------------------------------------------------------------------------
| Doc 15 SEC-01, SEC-03, SEC-04 · Doc 01 N-01, N-05 — no report door opens onto another company
|--------------------------------------------------------------------------
|
| Two companies with the same golden week. Somebody who may do everything in the one knocks at every report door that takes
| an id, with an id of the other. The answer is the one for an id that does not exist, and the other company keeps every row
| as it was. The list of doors is read from the router: a new one without a row here turns the first test red.
|
*/

/** route name → what is sent beside the id, and whose id it is */
const REPORT_DOORS = [
    'reports.live.queue' => ['queue', []],
    'reports.live.agent' => ['agent', []],
    'reports.live.reassign' => ['ticket', []],
    'reports.live.undo' => ['ticket', []],
    'reports.live.pull_in' => ['queue', []],
    'reports.live.recipients' => ['queue', []],
    'reports.dashboards.show' => ['board', []],
    'reports.dashboards.panels' => ['board', []],
    'reports.dashboards.copy' => ['board', []],
    'reports.dashboards.update' => ['board', ['version' => 1, 'name' => 'Taken over', 'widgets' => [], 'ask' => ['preset' => 'last_7_days']]],
    'reports.dashboards.share' => ['board', ['version' => 1, 'sharing' => 'tenant']],
    'reports.dashboards.tv' => ['board', ['version' => 1, 'tv' => ['rotate' => 30]]],
    'reports.dashboards.destroy' => ['board', []],
    'reports.walls.revoke' => ['screen', []],
    'reports.exports.retry' => ['export', []],
    'reports.exports.cancel' => ['export', []],
    'reports.exports.file' => ['export', []],
    'reports.schedules.history' => ['schedule', []],
    'reports.schedules.update' => ['schedule', ['name' => 'Taken over']],
    'reports.schedules.pause' => ['schedule', []],
    'reports.schedules.resume' => ['schedule', []],
    'reports.schedules.send' => ['schedule', []],
    'reports.schedules.destroy' => ['schedule', []],
];

/** Parameters that are words of the product and not ids of anybody's row, and the link of a wall, which is a secret of its own. */
const REPORT_WORDS = ['reports.choices', 'reports.preferences', 'reports.show', 'reports.panels', 'reports.api.show', 'reports.tv.wall', 'reports.tv.numbers'];

/** @return array<string, string> what the other company made: a board, its wall, a file, a schedule; and its own people and work */
function madeBy(GoldenScene $scene): array
{
    $ask = ['preset' => 'custom', 'from' => $scene->range()->firstDay(), 'to' => $scene->range()->lastDay()];
    $door = static function (string $path, array $body) use ($scene): TestResponse {
        app('auth')->forgetGuards();

        return test()->actingAs($scene->boss, 'staff')->postJson('https://localhost/reports/'.$path, $body)->assertSuccessful();
    };
    $board = $door('dashboards', ['name' => 'Secret board', 'ask' => $ask, 'widgets' => [['id' => 'a', 'x' => 0, 'y' => 0, 'w' => 6, 'h' => 4, 'spec' => ['type' => 'kpi_card', 'metrics' => ['tickets.created']]]]])->json('id');
    $wall = $door('walls', ['dashboard_id' => $board, 'label' => 'Secret lobby', 'days' => 30])->json();
    $export = $door('exports', ['target' => ['kind' => 'dashboard', 'key' => $board], 'format' => 'csv', 'ask' => $ask])->json('export.id');
    $schedule = $door('schedules', ['name' => 'Secret schedule', 'target' => ['kind' => 'dashboard', 'key' => $board], 'ask' => ['preset' => 'last_7_days'], 'format' => 'csv', 'cadence' => 'daily', 'time' => '08:00', 'recipients' => ['users' => [$scene->boss->identifier()], 'roles' => []]])->json('id');
    bindTenant($scene->tenant);
    app(ExportMaker::class)->run($export);
    expect(DB::table('report_exports')->where('id', $export)->value('state'))->toBe('done');

    return ['board' => $board, 'screen' => $wall['id'], 'wall' => basename((string) $wall['url']), 'export' => $export, 'schedule' => $schedule,
        'queue' => $scene->week->paymentsQueue, 'agent' => $scene->week->abeba, 'ticket' => $scene->week->tickets['one']->id, 'department' => $scene->week->payments, 'team' => $scene->week->team,
        'role' => (string) Role::query()->value('id'), 'person' => $scene->boss->identifier()];
}

/** Every row of the reports of a company, and how many marks were left elsewhere. @return array<string, mixed> */
function rowsOfReports(GoldenScene $scene): array
{
    return asTenant($scene->tenant, static function (): array {
        $out = [];
        foreach (['report_dashboards', 'report_tv_screens', 'report_exports', 'report_schedules', 'report_deliveries', 'report_preferences'] as $table) {
            $out[$table] = DB::table($table)->orderBy('id')->get()->map(static fn (object $row): array => array_diff_key((array) $row, ['last_seen_at' => 1]))->all();
        }
        foreach (['audit_log', 'report_facts', 'events', 'tickets'] as $table) {
            $out[$table] = DB::table($table)->count();
        }

        return $out;
    });
}

/** The answer without what belongs to this one question: its trace, and the id that was sent. */
function saidOf(TestResponse $answer, string $sent): string
{
    $body = json_decode(str_replace($sent, '{id}', (string) $answer->getContent()), true);
    if (is_array($body)) {
        unset($body['trace_id'], $body['as_of_us'], $body['at']);
    }

    return $answer->status().' '.json_encode($body);
}

/** @param Closure(GoldenScene, GoldenScene, array<string, string>): void $test mine, theirs, and what theirs made */
function twoCompanies(Closure $test): void
{
    config(['app.debug' => false, 'media.disk' => 'media']);
    Storage::fake('media');
    GoldenScene::run(function (GoldenScene $theirs) use ($test): void {
        $made = madeBy($theirs);
        GoldenScene::run(function (GoldenScene $mine) use ($theirs, $made, $test): void {
            app('auth')->forgetGuards();
            $test($mine, $theirs, $made);
        });
    });
}

it('answers a foreign id at every report door as it answers one that does not exist, and touches nothing (N-01, SEC-01, SEC-03)', function (): void {
    $doors = [];
    foreach (Route::getRoutes() as $route) {
        if (str_starts_with((string) $route->getName(), 'reports.') && $route->parameterNames() !== []) {
            $doors[$route->getName()] = $route;
        }
    }
    expect(array_diff(array_keys($doors), array_keys(REPORT_DOORS), REPORT_WORDS))->toBe([], 'a door that takes an id has no row in this test')
        ->and(array_diff(array_keys(REPORT_DOORS), array_keys($doors)))->toBe([]);

    twoCompanies(function (GoldenScene $mine, GoldenScene $theirs, array $made) use ($doors): void {
        $before = rowsOfReports($theirs);
        foreach (REPORT_DOORS as $name => [$kind, $body]) {
            $route = $doors[$name];
            $method = array_values(array_diff($route->methods(), ['HEAD']))[0];
            $knock = static function (string $id) use ($mine, $route, $method, $body): TestResponse {
                $with = array_fill_keys($route->parameterNames(), $id);
                if (isset($with['recordId'])) {
                    $with['recordId'] = (string) Str::uuid7();
                }

                return test()->actingAs($mine->boss, 'staff')->json($method, route((string) $route->getName(), $with), $body);
            };
            $nobody = (string) Str::uuid7();
            $foreign = $knock($made[$kind]);
            expect($foreign->status())->toBe(404, $name)
                ->and(saidOf($foreign, $made[$kind]))->toBe(saidOf($knock($nobody), $nobody), $name)
                ->and($foreign->getContent())->not->toContain('Secret');
        }
        expect(rowsOfReports($theirs))->toEqual($before);
    });
});

it('takes no id of another company inside a body, a filter or a question (N-01, SEC-01)', function (): void {
    twoCompanies(function (GoldenScene $mine, GoldenScene $theirs, array $made): void {
        $before = rowsOfReports($theirs);
        $ask = ['preset' => 'custom', 'from' => $mine->range()->firstDay(), 'to' => $mine->range()->lastDay()];
        $card = ['type' => 'kpi_card', 'metrics' => ['agent.resolved']];
        $widgets = [['id' => 'a', 'x' => 0, 'y' => 0, 'w' => 6, 'h' => 4, 'spec' => $card]];
        $schedule = ['name' => 'Mine', 'target' => ['kind' => 'report', 'key' => 'agent'], 'ask' => ['preset' => 'last_7_days'], 'format' => 'csv', 'cadence' => 'daily', 'time' => '08:00'];
        $me = ['users' => [$mine->boss->identifier()], 'roles' => []];
        $cases = [
            'a wall of their board' => ['POST', 'walls', 'board', static fn (string $id): array => ['dashboard_id' => $id, 'label' => 'Lobby', 'days' => 30]],
            'a file of their board' => ['POST', 'exports', 'board', static fn (string $id): array => ['target' => ['kind' => 'dashboard', 'key' => $id], 'format' => 'csv', 'ask' => $ask]],
            'an order for their board' => ['POST', 'schedules', 'board', static fn (string $id): array => ['target' => ['kind' => 'dashboard', 'key' => $id], 'recipients' => $me] + $schedule],
            'an order to their person' => ['POST', 'schedules', 'person', static fn (string $id): array => ['recipients' => ['users' => [$id], 'roles' => []]] + $schedule],
            'an order to their role' => ['POST', 'schedules', 'role', static fn (string $id): array => ['recipients' => ['users' => [], 'roles' => [$id]]] + $schedule],
            'the eyes of their role' => ['POST', 'dashboards/preview', 'role', static fn (string $id): array => ['as' => $id, 'ask' => $ask, 'widgets' => $widgets]],
            'who sees it in their team' => ['POST', 'dashboards/audience', 'team', static fn (string $id): array => ['sharing' => 'teams', 'team_ids' => [$id], 'ask' => $ask, 'widgets' => $widgets]],
            'a filter on their queue' => ['POST', 'data/panel', 'queue', static fn (string $id): array => ['spec' => $card, 'ask' => $ask + ['filters' => ['queue' => [$id]]]]],
            'a filter on their person' => ['POST', 'data/panel', 'agent', static fn (string $id): array => ['spec' => $card, 'ask' => $ask + ['filters' => ['agent' => [$id]]]]],
        ];
        foreach ($cases as $case => [$method, $path, $kind, $body]) {
            $nobody = (string) Str::uuid7();
            $foreign = test()->actingAs($mine->boss, 'staff')->json($method, 'https://localhost/reports/'.$path, $body($made[$kind]));
            $unknown = test()->actingAs($mine->boss, 'staff')->json($method, 'https://localhost/reports/'.$path, $body($nobody));
            expect(saidOf($foreign, $made[$kind]))->toBe(saidOf($unknown, $nobody), $case)->and($foreign->status())->toBeLessThan(500, $case)
                ->and($foreign->getContent())->not->toContain('Secret');
        }
        foreach (['queue', 'department', 'agent', 'team'] as $kind) {
            $list = test()->getJson('https://localhost/reports/data/list?'.http_build_query($ask + ['metric' => 'agent.resolved', 'filters' => [$kind => [$made[$kind]]]]))->assertOk();
            expect($list->json('total'))->toBe(0, $kind);
            $live = test()->getJson('https://localhost/reports/live/data?'.http_build_query(['department' => $made[$kind]]));
            expect($live->getContent())->not->toContain($made['queue'])->not->toContain($made['agent']);
        }
        // Shared with a team of theirs: the team does not exist here, so nobody new may see it.
        $own = test()->postJson('https://localhost/reports/dashboards', ['name' => 'Mine', 'ask' => $ask, 'widgets' => $widgets])->assertCreated()->json();
        $shared = test()->putJson('https://localhost/reports/dashboards/'.$own['id'].'/sharing', ['version' => $own['version'] ?? 1, 'sharing' => 'teams', 'team_ids' => [$made['team']]]);
        bindTenant($mine->tenant);
        expect((string) DB::table('report_dashboards')->where('id', $own['id'])->value('team_ids'))->not->toContain($made['team'])->and($shared->status())->toBeLessThan(500);

        // No list of mine names anything of theirs, and the cursor of a list is no key to another one.
        foreach (['dashboards', 'walls', 'exports', 'exports/list', 'schedules', 'schedules/list', 'schedules/people', 'data/feed', 'live/data', 'live/alerts'] as $path) {
            $page = test()->getJson('https://localhost/reports/'.$path);
            expect($page->status())->toBe(200, $path)->and($page->getContent())->not->toContain('Secret')->not->toContain($made['person'])->not->toContain($theirs->tenant->identifier());
        }
        expect(rowsOfReports($theirs))->toEqual($before);
    });
});

it('draws on a wall the company of the link, whoever is signed in beside it (SEC-04, N-01)', function (): void {
    twoCompanies(function (GoldenScene $mine, GoldenScene $theirs, array $made): void {
        bindTenant($theirs->tenant);
        $world = $theirs->week->world;
        $world->ticket($world->day(1, '10:00'), $world->chat($world->customer('Ninth')), ['department_id' => $theirs->week->payments])->save();
        app(App\Domain\Reports\Store\Filler::class)->fill();
        $theirs->count();
        commitFixtures();

        $wall = test()->actingAs($mine->boss, 'staff')->getJson('https://localhost/reports/tv/'.$made['wall'].'/numbers')->assertOk();
        expect($wall->json('panels.a.metrics.0.total.value'))->toEqual(9); // theirs has one more than mine
        // The link opens its wall and nothing else of the company it belongs to.
        app('auth')->forgetGuards();
        foreach (['reports/dashboards/'.$made['board'].'/panels', 'reports/exports/'.$made['export'].'/file'] as $path) {
            expect(test()->getJson('https://localhost/'.$path, ['Authorization' => 'Bearer '.$made['wall']])->status())->toBeIn([302, 401, 403, 404]);
        }
        expect(test()->getJson('https://localhost/api/v1/reports/tickets.created', ['Authorization' => 'Bearer '.$made['wall']])->status())->toBe(401);
    });
});
