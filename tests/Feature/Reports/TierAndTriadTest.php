<?php

declare(strict_types=1);

use App\Domain\Reports\Dashboards\BoardStarters;
use App\Domain\Reports\Exports\ExportMaker;
use App\Domain\Reports\Exports\ExportStore;
use App\Domain\Reports\Exports\ExportTarget;
use App\Domain\Reports\Pages\ReportBook;
use App\Domain\Reports\Query\MetricQuery;
use App\Domain\Reports\Query\MetricRefused;
use App\Domain\Reports\Query\PanelSpec;
use App\Domain\Reports\Query\ReportAsk;
use App\Domain\Reports\Query\ReportFilters;
use App\Domain\Reports\Registry\Families\Ai;
use App\Domain\Reports\Registry\Metric;
use App\Domain\Reports\Registry\MetricRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\GoldenScene;

/*
|--------------------------------------------------------------------------
| Doc 15 BR-03, FR-05, AC-05 and BR-05, AC-08 — two things no surface can be talked into
|--------------------------------------------------------------------------
|
| A live number never stands beside a counted one, and the AI's resolution rate never stands without what customers thought of
| it and how many had to come back. Both are refused when a widget is saved and again when it is shown, because a widget can
| also come into the store by another way.
|
*/

/** @return array<string, mixed> */
function tierAsk(GoldenScene $scene): array
{
    return ['preset' => 'custom', 'from' => $scene->week->world->day(0, ''), 'to' => $scene->week->world->day(6, ''), 'compare' => 'none'];
}

/** A shape of this type that lacks nothing but what the test takes from it. @param list<string> $metrics */
function shapeOf(string $type, array $metrics): array
{
    return ['type' => $type, 'metrics' => $metrics, 'by' => match ($type) {
        'bar', 'pie', 'table' => ['channel'], 'leaderboard' => ['queue'], default => [],
    }];
}

/** Written past the door of the builder, as an older version or a hand in the database could have. */
function plantBoard(GoldenScene $scene, array $specs): string
{
    $widgets = [];
    foreach (array_values($specs) as $i => $spec) {
        $widgets[] = ['id' => 'w'.$i, 'x' => ($i % 2) * 6, 'y' => intdiv($i, 2) * 5, 'w' => 6, 'h' => 5, 'spec' => $spec];
    }

    return $scene->week->world->insert('report_dashboards', ['id' => (string) Str::uuid7(), 'owner_id' => $scene->boss->identifier(), 'name' => 'Planted', 'widgets' => $widgets]);
}

function csvOf(GoldenScene $scene, string $kind, string $key): string
{
    bindTenant($scene->tenant);
    $store = app(ExportStore::class);
    $id = $store->request($scene->boss, ExportTarget::from(['kind' => $kind, 'key' => $key]), 'csv', ReportAsk::from(tierAsk($scene)), $scene->viewer(), 'en');
    app(ExportMaker::class)->run($id);

    return (string) Storage::disk('media')->get((string) $store->find($id)?->path);
}

it('builds no panel that mixes live and counted numbers, of any type, and shows none that was stored (AC-05, BR-03)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $registry = app(MetricRegistry::class);
        $mixed = [];
        foreach (array_keys(PanelSpec::TYPES) as $type) {
            if ($type === 'activity_feed') {
                continue; // it takes no number at all, see below
            }
            $mixed[$type] = shapeOf($type, ['tickets.created', 'live.waiting']);
            $codes = array_column(PanelSpec::read($mixed[$type])->faults($registry), 'code');
            expect($codes)->toContain('tiers_mixed');
            if ($type !== 'kpi_card') { // a chart is always history (FR-13)
                expect(array_column(PanelSpec::read(shapeOf($type, ['live.waiting']))->faults($registry), 'code'))->toContain('live_in_history');
            }
        }
        $mixed['activity_feed'] = shapeOf('activity_feed', ['tickets.created']);
        expect(array_column(PanelSpec::read($mixed['activity_feed'])->faults($registry), 'code'))->toBe(['feed_takes_no_metric']);

        foreach ($mixed as $type => $spec) {
            $refused = test()->actingAs($scene->boss, 'staff')->postJson('https://localhost/reports/dashboards', ['name' => 'Mixed', 'widgets' => [['id' => 'a', 'x' => 0, 'y' => 0, 'w' => 6, 'h' => 5, 'spec' => $spec]], 'ask' => tierAsk($scene)]);
            $refused->assertStatus(422);
            expect(test()->postJson('https://localhost/reports/data/panel', ['ask' => tierAsk($scene), 'spec' => $spec])->json('panel'))->toMatchArray(['state' => 'needs_update'])->not->toHaveKey('metrics');
        }
        foreach (test()->getJson('https://localhost/reports/dashboards/'.plantBoard($scene, $mixed).'/panels?'.http_build_query(tierAsk($scene)))->assertOk()->json('panels') as $panel) {
            expect($panel['state'])->toBe('needs_update')->and(array_intersect(['metrics', 'rows', 'series', 'cells', 'feed'], array_keys($panel)))->toBe([]);
        }
    });
});

it('gives no live number as history: not in a list, a file, the API or the query itself (AC-05, BR-03, FR-05)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        Storage::fake('media');
        config(['media.disk' => 'media']);
        $live = array_values(array_filter(app(MetricRegistry::class)->all(), static fn (Metric $metric): bool => $metric->live()));
        expect($live)->not->toBe([]);
        $token = $scene->apiKey();
        foreach ($live as $metric) {
            bindTenant($scene->tenant);
            foreach (['total', 'series', 'heatmap', 'breakdown'] as $way) {
                $ask = match ($way) {
                    'series' => [$metric->key, $scene->range(), 'day', ReportFilters::none(), $scene->viewer()],
                    'breakdown' => [$metric->key, $scene->range(), ['department'], ReportFilters::none(), $scene->viewer()],
                    default => [$metric->key, $scene->range(), ReportFilters::none(), $scene->viewer()],
                };
                expect(fn () => app(MetricQuery::class)->{$way}(...$ask))->toThrow(MetricRefused::class);
            }
            $scene->api($token, $metric->key, tierAsk($scene))->assertStatus(422)->assertJsonPath('reason', 'live_tier')->assertJsonMissingPath('metrics');
            test()->actingAs($scene->boss, 'staff')->getJson('https://localhost/reports/data/list?'.http_build_query(tierAsk($scene) + ['metric' => $metric->key]))->assertStatus(422)->assertJsonPath('reason', 'live_tier');
            $shown = test()->postJson('https://localhost/reports/data/panel', ['ask' => tierAsk($scene), 'spec' => shapeOf('kpi_card', [$metric->key])])->json('panel');
            expect($shown['state'])->toBe('live')->and($shown['tier'])->toBe('realtime')->and(array_column($shown['metrics'], 'total'))->toBe([]); // the words and the label, never a value
        }
        // A dashboard of both, each in its own widget: the file holds the counted one and says by name what it left out.
        $board = plantBoard($scene, [shapeOf('kpi_card', ['tickets.created']), ['title' => 'Right now'] + shapeOf('kpi_card', ['live.waiting']), shapeOf('activity_feed', [])]);
        $file = csvOf($scene, 'dashboard', $board);
        expect($file)->toContain('tickets.created')->toContain('Right now')->toContain('a live figure')->not->toContain('live.waiting');
        foreach (ReportBook::families() as $family) {
            expect(csvOf($scene, 'report', $family))->not->toContain('live.');
        }
    });
});

it('never shows the AI resolution rate without its two companions: not built, not stored, not exported, not by API (AC-08, BR-05)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        Storage::fake('media');
        config(['media.disk' => 'media']);
        [$rate, $liked, $back] = Ai::TRIAD;
        $registry = app(MetricRegistry::class);
        $lonely = [];
        foreach (array_keys(array_diff_key(PanelSpec::TYPES, ['activity_feed' => 1])) as $type) {
            foreach ([[$rate], [$rate, $liked], [$rate, $back]] as $metrics) {
                $spec = shapeOf($type, $metrics);
                $faults = array_values(array_filter(PanelSpec::read($spec)->faults($registry), static fn (array $fault): bool => $fault['code'] === 'companions_missing'));
                expect($faults)->toHaveCount(1)->and($faults[0]['metric'])->toBe($rate)->and($faults[0]['needs'])->toBe(array_values(array_diff([$liked, $back], $metrics)));
                $lonely[] = $spec;
            }
        }
        foreach ($lonely as $spec) {
            test()->actingAs($scene->boss, 'staff')->postJson('https://localhost/reports/dashboards', ['name' => 'Alone', 'widgets' => [['id' => 'a', 'x' => 0, 'y' => 0, 'w' => 6, 'h' => 5, 'spec' => $spec]], 'ask' => tierAsk($scene)])->assertStatus(422);
        }
        $widgets = array_map(static fn (array $spec, int $i): array => ['id' => 'w'.$i, 'x' => 0, 'y' => 0, 'w' => 6, 'h' => 5, 'spec' => $spec], array_slice($lonely, 0, 20), array_keys(array_slice($lonely, 0, 20)));
        $board = plantBoard($scene, array_slice($lonely, 0, 20));
        foreach ([
            test()->postJson('https://localhost/reports/dashboards/preview', ['ask' => tierAsk($scene), 'widgets' => $widgets]),
            test()->getJson("https://localhost/reports/dashboards/{$board}/panels?".http_build_query(tierAsk($scene))),
        ] as $answer) {
            $panels = $answer->assertOk()->json('panels');
            expect($panels)->toHaveCount(20);
            foreach ($panels as $panel) {
                expect($panel['state'])->toBe('needs_update')->and(array_intersect(['metrics', 'rows', 'series', 'cells'], array_keys($panel)))->toBe([]);
            }
        }
        expect(csvOf($scene, 'dashboard', $board))->not->toContain('ai.resolution_rate');

        // By API the three come together, in every shape it can be asked in; cut by something a companion cannot follow, none does.
        $token = $scene->apiKey();
        foreach ([[], ['by' => 'channel'], ['over_time' => 1]] as $shape) {
            $answer = $scene->api($token, $rate, tierAsk($scene) + $shape)->assertOk()->json();
            $values = array_column(array_column($answer['metrics'], 'total', 'key'), 'value');
            expect(array_column($answer['metrics'], 'key'))->toBe([$rate, $liked, $back])->and($values)->toEqual([50, 3, 50]); // worked out by hand, see GoldenWeek
        }
        $scene->api($token, $rate, tierAsk($scene) + ['by' => 'intent'])->assertStatus(422)->assertJsonMissingPath('metrics')->assertJsonPath('faults.0.code', 'dimension_not_allowed');

        // What we ship ourselves keeps the rule too: every panel of every report, the home cards and the ready-made boards.
        $book = app(ReportBook::class);
        $shipped = [];
        foreach (ReportBook::families() as $family) {
            array_push($shipped, ...array_values($book->kpis($family)), ...array_column($book->panels($family), 'spec'));
        }
        foreach (array_column(BoardStarters::offer(true), 'id') as $id) {
            foreach (BoardStarters::get((string) $id)['widgets'] ?? [] as $widget) {
                $shipped[] = $widget->panel();
            }
        }
        $with = array_filter($shipped, static fn (PanelSpec $spec): bool => in_array($rate, $spec->metrics, true));
        expect($with)->not->toBe([]);
        foreach ($with as $spec) {
            expect(array_diff(Ai::TRIAD, $spec->metrics))->toBe([]);
        }
        $card = test()->actingAs($scene->boss, 'staff')->getJson('https://localhost/reports/data/cards?family=ai')->json('cards.ai.metrics');
        expect(array_column($card, 'key'))->toBe(Ai::TRIAD);
        bindTenant($scene->tenant);
        expect(DB::table('report_dashboards')->where('name', 'Alone')->count())->toBe(0);
    });
});

it('keeps the rule in the registry, where no surface can forget it (AC-08, T-01)', function (): void {
    expect(app(MetricRegistry::class)->get('ai.resolution_rate')->companions)->toBe(['csat.ai.avg', 'ai.reopen_rate']);
    // and no other number is the same rate under another name
    $same = array_filter(app(MetricRegistry::class)->all(), static fn (Metric $metric): bool => $metric->kind === 'rate' && $metric->of->fact === 'ai.contact' && ($metric->of->where['ended'] ?? null) === 'resolved');
    expect(array_column(array_values($same), 'key'))->toBe(['ai.resolution_rate']);
});
