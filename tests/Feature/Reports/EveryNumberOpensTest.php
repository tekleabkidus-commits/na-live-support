<?php

declare(strict_types=1);

use App\Domain\Reports\Query\DrillDown;
use App\Domain\Reports\Query\Names;
use App\Domain\Reports\Query\PanelReader;
use App\Domain\Reports\Query\PanelSpec;
use App\Domain\Reports\Query\ReportFilters;
use App\Domain\Reports\Query\ReportRange;
use App\Domain\Reports\Store\Filler;
use Illuminate\Support\Facades\DB;
use Tests\Support\GoldenScene;

/*
 * Doc 15 BR-06: every number on a report page opens the things it was counted from, also the ones between the lines: one
 * cell of a heat map, one hour of a line, "no queue", one step of an age. Expected values: the golden week.
 */

/** @return array<string, mixed> */
function goldenPanel(GoldenScene $scene, array $spec, ?ReportRange $range = null, array $filters = []): array
{
    return app(PanelReader::class)->read(PanelSpec::read($spec), $range ?? $scene->range(), ReportFilters::from($filters), $scene->viewer(), 'en');
}

/** @return array<string, mixed> */
function goldenList(GoldenScene $scene, string $metric, array $filters, string $side = 'value', ?ReportRange $range = null): array
{
    return app(DrillDown::class)->page($metric, $side, $range ?? $scene->range(), ReportFilters::from($filters), $scene->viewer(), $scene->boss, 'en');
}

test('each cell of a heat map opens exactly its own weekday and hour (BR-06, FR-08)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $panel = goldenPanel($scene, ['type' => 'heatmap', 'metrics' => ['tickets.created']]);
        // Saturday 09:00 to 10:00: two opened by hand.
        $cells = array_column($panel['cells'], 'value', null);
        expect(array_sum($cells))->toBe(8.0);
        foreach ($panel['cells'] as $cell) {
            expect(goldenList($scene, 'tickets.created', ['weekday' => [(string) $cell['weekday']], 'hour' => [(string) $cell['hour']]])['total'])->toBe((int) $cell['value']);
        }
        $list = goldenList($scene, 'tickets.created', ['weekday' => ['6'], 'hour' => ['9']]);
        expect(array_column(array_column($list['rows'], 'ticket'), 'id'))->toEqualCanonicalizing([$scene->week->tickets['again']->id, $scene->week->tickets['nine']->id])
            ->and(goldenList($scene, 'tickets.created', ['weekday' => ['7']])['total'])->toBe(0);
    });
});

test('Sunday is the seventh day of the heat map, not the one before Monday (BR-06, FR-08)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $world = $scene->week->world;
        $late = $world->ticket($world->day(6, '22:30'), $world->chat($world->customer('Sunday')))->save();
        app(Filler::class)->fill();
        $scene->count();
        $sunday = array_values(array_filter(goldenPanel($scene, ['type' => 'heatmap', 'metrics' => ['tickets.created']])['cells'], static fn (array $cell): bool => $cell['weekday'] === 7 && $cell['value'] > 0));
        expect(array_column($sunday, 'hour'))->toBe([22]);
        $list = goldenList($scene, 'tickets.created', ['weekday' => ['7'], 'hour' => ['22']]);
        expect(array_column(array_column($list['rows'], 'ticket'), 'id'))->toBe([$late->id]);
    }, counted: false);
});

test('a point of an hourly line opens that hour and not its whole day (BR-06)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $monday = ReportRange::preset('custom', $scene->week->world->zone, now()->toDateTimeImmutable(), $scene->week->world->day(0, ''), $scene->week->world->day(0, ''));
        $panel = goldenPanel($scene, ['type' => 'line', 'metrics' => ['tickets.created']], $monday);
        expect($panel['grain'])->toBe('hour')->and($panel['buckets'])->toHaveCount(24);
        $values = $panel['series'][0]['values'];
        expect($values[9])->toBe(2.0)->and($values[17])->toBe(1.0)->and(array_sum($values))->toBe(3.0); // 09:00, 09:10 (merged later) and 17:50
        foreach ($panel['buckets'] as $i => $bucket) {
            expect(goldenList($scene, 'tickets.created', ['moment' => [$bucket['at']]], range: $monday)['total'])->toBe((int) $values[$i]);
        }
    });
});

test('a number counted by the day is drawn by the day, also in a short range (B5-F04)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $three = ReportRange::preset('custom', $scene->week->world->zone, now()->toDateTimeImmutable(), $scene->week->world->day(0, ''), $scene->week->world->day(2, ''));
        $panel = goldenPanel($scene, ['type' => 'line', 'metrics' => ['livechat.opens', 'livechat.chats_started']], $three);
        expect($panel['grain'])->toBe('day')->and($panel['buckets'])->toHaveCount(3)
            ->and($panel['series'][0]['values'])->toBe([0.0, 40.0, 0.0])->and($panel['series'][1]['values'])->toBe([0.0, 1.0, 1.0]);
    });
});

test('"no queue" can be filtered, listed and chosen like any queue (BR-06, B5-F02)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        // Opened: 1, 2, 7 wait for Payments and 3, 4 for Support; 6, 8 and 9 never stood in a queue.
        $rows = goldenPanel($scene, ['type' => 'table', 'metrics' => ['agent.handled'], 'by' => ['queue']])['rows'];
        $none = ['queue' => [ReportFilters::NONE]];
        $age = goldenPanel($scene, ['type' => 'kpi_card', 'metrics' => ['tickets.backlog']], filters: $none);
        expect($age['metrics'][0]['total']['value'])->toBe(2.0) // 8 and 9 are open and in no queue
            ->and(goldenList($scene, 'tickets.backlog', $none)['total'])->toBe(2)
            ->and(goldenList($scene, 'tickets.backlog', ['queue' => [ReportFilters::NONE, $scene->week->paymentsQueue]])['total'])->toBe(3);
        $choices = app(Names::class)->choices('queue', $scene->viewer(), 'en');
        expect($choices[0])->toBe(['id' => ReportFilters::NONE, 'label' => 'No queue'])
            ->and(app(Names::class)->chosen('queue', [ReportFilters::NONE], $scene->viewer(), 'en'))->toBe([ReportFilters::NONE => ['label' => 'No queue', 'deleted' => false]])
            ->and(array_column(array_merge(...array_column($rows, 'group')), 'label'))->not->toContain('—');
    });
});

test('a cut by weekday belongs to lists only; a number refuses it, and nonsense is refused everywhere', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        expect(goldenPanel($scene, ['type' => 'kpi_card', 'metrics' => ['tickets.created']], filters: ['weekday' => ['6']])['state'])->toBe('unavailable')
            ->and(static fn () => ReportFilters::from(['weekday' => ['8']]))->toThrow(InvalidArgumentException::class)
            ->and(static fn () => ReportFilters::from(['hour' => ['24']]))->toThrow(InvalidArgumentException::class)
            ->and(static fn () => ReportFilters::from(['moment' => ['yesterday']]))->toThrow(InvalidArgumentException::class);
    });
});

test('the age of open work comes in five steps, the oldest always among them, and each step opens its tickets (B5-G03, BR-06)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $panel = goldenPanel($scene, ['type' => 'bar', 'metrics' => ['tickets.backlog_age'], 'by' => ['opened'], 'options' => ['draw' => 'steps', 'limit' => 100]]);
        $steps = array_map(static fn (array $row): array => [$row['group'][0]['label'], $row['cells']['tickets.backlog_age']['value']], $panel['rows']);
        // Sunday evening: 8 and 9 of Saturday and 7 of Friday, 4 of Wednesday.
        expect($steps)->toBe([['< 1 day', 0.0], ['1–3 days', 3.0], ['3–7 days', 1.0], ['7–30 days', 0.0], ['> 30 days', 0.0]]);
        foreach ($panel['rows'] as $row) {
            expect(goldenList($scene, 'tickets.backlog_age', ['opened' => [$row['group'][0]['id']]])['total'])->toBe((int) $row['cells']['tickets.backlog_age']['value']);
        }
    });
});

test('a table says how many rows there are in truth, also beyond five hundred (FR-14)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $tags = '{'.implode(',', array_map(static fn (int $i): string => 'tag'.$i, range(1, 620))).'}';
        DB::table('reports_aggregates')->where('metric', 'ticket.created')->update(['tags' => $tags]);
        $panel = goldenPanel($scene, ['type' => 'table', 'metrics' => ['tickets.created'], 'by' => ['tag']]);
        expect($panel['count'])->toBe(620)->and($panel['rows'])->toHaveCount(100)->and($panel['more'])->toBe(520);
    });
});

test('the parts of a ring say their share and add up to the whole, and every row is there (B5-A03)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $panel = goldenPanel($scene, ['type' => 'pie', 'metrics' => ['tickets.created'], 'by' => ['source']]);
        $cells = array_map(static fn (array $row): array => $row['cells']['tickets.created'], $panel['rows']);
        expect(array_column($cells, 'value'))->toBe([7.0, 1.0])->and(array_column($cells, 'share'))->toBe([87.5, 12.5])->and($panel)->not->toHaveKey('rest');

        // Nine customers wrote on Saturday through nine bots of their own: six are drawn, three are said together.
        $world = $scene->week->world;
        foreach (range(1, 9) as $n) {
            for ($i = 0; $i < $n; $i++) {
                $world->message($world->day(5, '12:00:00'), $world->chat($world->customer("Ring {$n} {$i}"), 'telegram', "bot-{$n}"), 'customer');
            }
        }
        bindTenant($scene->tenant);
        app(Filler::class)->fill();
        $scene->count();
        $saturday = ReportRange::preset('custom', $world->zone, now()->toDateTimeImmutable(), $world->day(5, ''), $world->day(5, ''));
        $panel = goldenPanel($scene, ['type' => 'pie', 'metrics' => ['telegram.messages_in'], 'by' => ['endpoint']], $saturday);
        expect($panel['count'])->toBe(10)->and($panel['rows'])->toHaveCount(10)->and($panel['more'])->toBe(0)
            ->and($panel['rest']['value'])->toBe(7.0) // 3 + 2 + 1 and the one message of ticket 7
            ->and(round($panel['rest']['share'], 4))->toBe(round(7 / 46 * 100, 4));
    });
});

test('a ranking shows how each place came about: its own line, which adds up to its number (B5-A07)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $panel = goldenPanel($scene, ['type' => 'leaderboard', 'metrics' => ['agent.resolved'], 'by' => ['agent']]);
        $lines = [];
        foreach ($panel['rows'] as $row) {
            $lines[$row['group'][0]['label']] = array_column($row['spark'], 'value');
            expect(array_sum($lines[$row['group'][0]['label']]))->toBe($row['cells']['agent.resolved']['value']);
        }
        expect($lines)->toBe(['Abeba Golden' => [1.0, 1.0, 1.0, 0.0, 0.0, 0.0, 0.0], 'Biruk Golden' => [0.0, 1.0, 0.0, 0.0, 0.0, 0.0, 0.0]]);
    });
});

test('none is 0, and a rate of nothing is no number (B5-F10)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $sunday = ReportRange::preset('custom', $scene->week->world->zone, now()->toDateTimeImmutable(), $scene->week->world->day(6, ''), $scene->week->world->day(6, ''));
        $panel = goldenPanel($scene, ['type' => 'kpi_card', 'metrics' => ['tickets.created', 'agent.reopen_rate']], $sunday);
        expect($panel['metrics'][0]['total']['value'])->toBe(0.0)->and($panel['metrics'][1]['total']['value'])->toBeNull();
    });
});

test('money is marked as money that was spent (B5-G11, SEC-06)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $panel = goldenPanel($scene, ['type' => 'kpi_card', 'metrics' => ['ai.cost', 'tickets.created']]);
        expect(array_column($panel['metrics'], 'spend'))->toBe([true, false]);
    });
});

test('an exported list keeps the cut of its cell (B5-F16)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $rows = iterator_to_array(app(DrillDown::class)->all('tickets.created', 'value', $scene->range(), ReportFilters::from(['weekday' => ['6'], 'hour' => ['9']]), $scene->viewer(), $scene->boss, 'en'), false);
        expect($rows)->toHaveCount(2);
    });
});

test('a level says at the end of its line what its card says: backlog, utilisation, balance (B5-G03, AC-01)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        // Until Tuesday evening: ticket 1, 2 and 3 are solved, so nobody holds anything, and eight places are free.
        $tuesday = ReportRange::preset('custom', $scene->week->world->zone, now()->toDateTimeImmutable(), $scene->week->world->day(0, ''), $scene->week->world->day(1, ''));
        foreach ([[$tuesday, 0.0], [$scene->range(), 37.5]] as [$range, $expected]) {
            foreach (['tickets.backlog', 'team.utilisation', 'team.balance'] as $key) {
                $panel = goldenPanel($scene, ['type' => 'line', 'metrics' => [$key]], $range);
                $values = $panel['series'][0]['values'];
                expect(end($values))->toBe($panel['metrics'][0]['total']['value'], $key)->and($panel['metrics'][0]['level'])->toBe($key === 'tickets.backlog' || str_starts_with($key, 'team.'));
                if ($key === 'team.utilisation') {
                    expect($panel['metrics'][0]['total'])->toMatchArray(['value' => $expected, 'per' => 8.0]);
                }
            }
        }
    });
});

test('the day that is still running says so, and the small lines leave it out (B5-A08)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $now = app(App\Domain\Reports\Query\MetricQuery::class)->now();
        $range = ReportRange::preset('last_7_days', $scene->week->world->zone, $now);
        $buckets = goldenPanel($scene, ['type' => 'line', 'metrics' => ['tickets.created', 'tickets.closed']], $range, [])['buckets'] ?? [];
        expect(array_keys(array_filter($buckets, static fn (array $bucket): bool => isset($bucket['partial']))))->toBe([6])
            ->and(goldenPanel($scene, ['type' => 'kpi_card', 'metrics' => ['tickets.created']], $range)['metrics'][0]['spark'])->toHaveCount(6)
            ->and(goldenPanel($scene, ['type' => 'kpi_card', 'metrics' => ['tickets.backlog']], $range)['metrics'][0]['spark'])->toHaveCount(7) // a level is true at any hour
            ->and(array_filter(goldenPanel($scene, ['type' => 'line', 'metrics' => ['tickets.created']])['buckets'], static fn (array $bucket): bool => isset($bucket['partial'])))->toBe([]);
    });
});

test('a template is named with its language and a right as the roles page names it, in both languages (B5-C05)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $template = $scene->week->world->insert('sms_templates', ['name' => 'Good news', 'event' => 'service_announcement', 'language' => 'am']);
        $names = app(Names::class);
        foreach (['en' => ['Good news · Amharic', 'Export tickets'], 'am' => ['Good news · አማርኛ', trans('perm.tickets.export', [], 'am')]] as $language => [$first, $second]) {
            app()->setLocale($language);
            expect($names->of('template', [$template], $scene->viewer(), $language)[$template]['label'])->toBe($first)
                ->and(array_column($names->choices('template', $scene->viewer(), $language), 'label', 'id')[$template])->toBe($first)
                ->and($names->of('permission', ['tickets.export', 'gone.right'], $scene->viewer(), $language))->toBe(['tickets.export' => ['label' => $second, 'deleted' => false], 'gone.right' => ['label' => 'gone.right', 'deleted' => false]]);
        }
        app()->setLocale('en');
    });
});

test('an unusual hour is told with the topic in the reader’s words and links to the day it happened (FR-09, B5-E02)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $at = now('Africa/Addis_Ababa')->subDays(2)->setTime(15, 2);
        $scene->week->world->insert('ai_decisions', ['surface' => 'supervisor', 'task' => 'anomaly_scan', 'action' => 'anomaly_scan', 'provider' => 'rules', 'model' => 'rules', 'layer_hashes' => '{}', 'created_at' => $at->format('Y-m-d H:i:sP'),
            'response_payload' => ['alerts' => [['kind' => 'intent', 'intent' => 'deposits', 'current' => 5, 'baseline' => 1.2, 'delta_pct' => 317]]]]);
        foreach (['en' => 'Deposits', 'am' => trans('reports.value.intent.deposits', [], 'am')] as $language => $topic) {
            bindTenant($scene->tenant);
            $scene->boss->forceFill(['locale' => $language])->save();
            $told = test()->actingAs($scene->boss, 'staff')->getJson('https://localhost/reports/data/feed')->assertOk()->json('anomalies.0');
            expect($told['topic'])->toBe($topic)->and($told['report'])->toBe('ai')
                ->and($told['query'])->toBe(['preset' => 'custom', 'from' => $at->format('Y-m-d'), 'to' => $at->format('Y-m-d'), 'compare' => 'previous', 'filters' => ['intent' => ['deposits']]]);
        }
    });
});

test('without a comparison nothing is called new, and a number that is refused says its name (B5-F05, FR-14)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $alone = goldenPanel($scene, ['type' => 'kpi_card', 'metrics' => ['tickets.created'], 'compare' => 'none']);
        expect($alone['metrics'][0]['total']['value'])->toBe(8.0)->and($alone['metrics'][0]['delta'])->toBeNull()
            ->and(goldenPanel($scene, ['type' => 'table', 'metrics' => ['tickets.created'], 'by' => ['queue'], 'compare' => 'none'])['metrics'][0]['delta'])->toBeNull()
            ->and(goldenPanel($scene, ['type' => 'line', 'metrics' => ['tickets.created'], 'compare' => 'none'])['metrics'][0]['delta'])->toBeNull();
        $refused = goldenPanel($scene, ['type' => 'kpi_card', 'metrics' => ['agent.tickets_per_active_hour']], filters: ['queue' => [ReportFilters::NONE]]);
        expect($refused['state'])->toBe('unavailable')->and($refused['dimension'])->toBe('queue')->and($refused['named'])->toBe(['Tickets per active hour']);
    });
});
