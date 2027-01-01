<?php

declare(strict_types=1);

use App\Domain\Reports\Query\DrillDown;
use App\Domain\Reports\Query\MetricQuery;
use App\Domain\Reports\Query\MetricRow;
use App\Domain\Reports\Query\ReportFilters;
use App\Domain\Reports\Query\ReportViewer;
use App\Domain\Reports\Registry\Measure;
use App\Domain\Reports\Registry\Metric;
use App\Domain\Reports\Registry\MetricRegistry;
use App\Models\Role;
use App\Models\User;
use App\Support\Rbac\CapabilityCacheInvalidator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\GoldenScene;

/*
|--------------------------------------------------------------------------
| Doc 15 BR-06, FR-08, US-07, SS-03, EC-07 — every number can be taken apart
|--------------------------------------------------------------------------
|
| For each number with a history: open the list behind it, work the number out again from the lines alone, and it must be the
| same. A rate has two lists, and each must give its side.
|
*/

/** What a side of a formula comes to, from the lines of its list. @param list<float> $values */
function fromLines(Measure $measure, array $values): ?float
{
    sort($values);
    $n = count($values);

    return match ($measure->op) {
        'count', 'running' => (float) $n,
        'sum' => array_sum($values),
        'avg' => $n === 0 ? null : array_sum($values) / $n,
        'max' => $n === 0 ? null : $values[$n - 1],
        'median' => $n === 0 ? null : ($values[intdiv($n - 1, 2)] + $values[intdiv($n, 2)]) / 2,
        'p90' => $n === 0 ? null : $values[(int) ceil($n * 0.9) - 1],
        default => null,
    };
}

/** @return list<string> what does not fit, in words */
function unexplained(GoldenScene $scene, ReportViewer $viewer, User $user, ReportFilters $filters): array
{
    $query = app(MetricQuery::class);
    $lists = app(DrillDown::class);
    $wrong = [];
    foreach (app(MetricRegistry::class)->all() as $metric) {
        if ($metric->live() || ($viewer->seesAll() === false && in_array('company_wide', $metric->notes, true)) || array_filter(array_keys($filters->chosen), static fn (string $dimension): bool => ! $metric->allows($dimension)) !== []) {
            continue;
        }
        $number = $query->total($metric->key, $scene->range(), $filters, $viewer);
        $one = in_array($metric->kind, Metric::ONE_LIST, true);
        $sides = $metric->per === null || $one ? ['value' => $metric->of] : ['of' => $metric->of, 'per' => $metric->per];
        $got = [];
        foreach ($sides as $side => $measure) {
            $values = [];
            foreach ($lists->all($metric->key, $side, $scene->range(), $filters, $viewer, $user, 'en') as $line) {
                $values[] = $line['value'];
            }
            $page = $lists->page($metric->key, $side, $scene->range(), $filters, $viewer, $user, 'en');
            if ($page['total'] !== count($values) || count($page['rows']) !== min(DrillDown::PAGE, count($values))) {
                $wrong[] = "{$metric->key} {$side}: the page says {$page['total']}, the whole list has ".count($values);
            }
            $got[$side] = fromLines($measure, $values);
        }
        $want = sidesOf($metric, $number, $scene);
        foreach ($got as $side => $value) {
            if (abs(($value ?? 0.0) - ($want[$side] ?? 0.0)) > 0.00001) {
                $wrong[] = "{$metric->key} {$side}: the number says ".json_encode($want[$side]).', its list '.json_encode($value);
            }
        }
    }

    return $wrong;
}

/** What each list has to add up to. @return array<string, float|null> */
function sidesOf(Metric $metric, MetricRow $number, GoldenScene $scene): array
{
    return match (true) {
        // Room is a setting and not a list, so the one list is the open work that somebody holds.
        in_array($metric->kind, Metric::ONE_LIST, true) => ['value' => $number->n],
        $metric->per !== null => ['of' => $number->of, 'per' => $number->per],
        $metric->kind === 'per_day' => ['value' => ($number->value ?? 0.0) * 7],    // the golden week has passed
        $metric->kind === 'pace' => ['value' => ($number->value ?? 0.0) * 168],
        default => ['value' => $number->value],
    };
}

it('works every number out again from the list behind it, both sides of every rate (BR-06, US-07)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        expect(unexplained($scene, $scene->viewer(), $scene->boss, ReportFilters::none()))->toBe([]);
        // The same through a filter, and with the eyes of somebody who sees one department.
        expect(unexplained($scene, $scene->viewer(), $scene->boss, ReportFilters::from(['department' => [$scene->week->payments]])))->toBe([])
            ->and(unexplained($scene, $scene->viewer(), $scene->boss, ReportFilters::from(['channel' => ['webchat'], 'language' => ['am']])))->toBe([]);
        bindTenant($scene->tenant);
        $lead = User::factory()->create();
        $lead->forceFill(['role_id' => Role::query()->create(['name' => 'Lead', 'color' => 'role-agent', 'permissions' => ['reports.view', 'reports.agents.individual', 'tickets.view'], 'scopes' => array_fill_keys(['tickets', 'conversations', 'customers', 'reports'], 'Dept')])->getKey()])->save();
        app(CapabilityCacheInvalidator::class)->forgetUser($lead);
        $scene->week->world->insert('user_departments', ['user_id' => $lead->identifier(), 'department_id' => $scene->week->support, 'kind' => 'direct']);
        expect(unexplained($scene, $scene->viewer($lead), $lead, ReportFilters::none()))->toBe([]);
    });
});

it('takes a disputed number apart line by line: who, when, and the merged ticket that is not in it (SS-03, EC-02)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $lines = static fn (string $key, string $side = 'value'): array => app(DrillDown::class)->page($key, $side, $scene->range(), ReportFilters::none(), $scene->viewer(), $scene->boss, 'en')['rows'];
        $of = static fn (array $rows): array => array_map(static fn (array $row): array => [array_search($row['ticket']['id'], array_map(static fn ($ticket): string => $ticket->id, $scene->week->tickets), true), $row['value'], $row['agent'] ?? null], $rows);
        // "Your first reply is wrong: 51,600 seconds?" — ticket 2: opened Monday 17:50, answered Tuesday 08:10.
        expect($of($lines('tickets.frt.p90')))->toBe([['four', 4200.0, 'Biruk Golden'], ['three', 300.0, 'Biruk Golden'], ['two', 51_600.0, 'Abeba Golden'], ['one', 300.0, 'Abeba Golden']]);
        // The merged ticket is a contact and says so; it is in no list of solved work.
        $merged = array_values(array_filter($lines('tickets.created'), static fn (array $row): bool => $row['ticket']['merged_into'] !== null));
        expect($merged)->toHaveCount(1)->and($merged[0]['ticket']['id'])->toBe($scene->week->tickets['merged']->id)
            ->and(array_column(array_column($lines('agent.resolved'), 'ticket'), 'id'))->not->toContain($scene->week->tickets['merged']->id);
    });
});

it('stops a list at 10,000 and says so, pages through all of them, and gives the whole set to a file (EC-07, NFR-04)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $at = $scene->week->world->at($scene->week->world->day(2, '12:00:00'));
        DB::connection('pgsql_platform')->statement("INSERT INTO report_facts (id, tenant_id, fact, source_type, source_id, occurred_at, bucket, channel, row_hash)
            SELECT gen_random_uuid(), ?, 'ticket.created', 'ticket', 'many-'||n, ?::timestamptz + n * interval '1 millisecond', ?::timestamptz, 'telegram', 'x' FROM generate_series(1, 10043) n", [$scene->tenant->identifier(), $at, $at]);
        $page = static fn (?string $cursor): array => app(DrillDown::class)->page('tickets.created', 'value', $scene->range(), ReportFilters::none(), $scene->viewer(), $scene->boss, 'en', $cursor, 1000);
        $seen = [];
        $cursor = null;
        $pages = 0;
        do {
            $answer = $page($cursor);
            expect([$answer['total'], $answer['capped'], $answer['cap']])->toBe([10_000, true, 10_000]);
            array_push($seen, ...array_column($answer['rows'], 'id'));
            $cursor = $answer['next'];
            $pages++;
        } while ($cursor !== null && $pages < 20);
        expect($pages)->toBe(10)->and($seen)->toHaveCount(10_000)->and(array_unique($seen))->toHaveCount(10_000);

        $all = 0;
        foreach (app(DrillDown::class)->all('tickets.created', 'value', $scene->range(), ReportFilters::none(), $scene->viewer(), $scene->boss, 'en') as $line) {
            $all++;
        }
        expect($all)->toBe(10_051); // 8 of the golden week and 10,043 more

        // A page mark from somewhere else is no way past the cap, or into anything.
        foreach ([base64_encode(json_encode([99_999, 1, (string) Str::uuid7()])), 'nonsense', base64_encode('["a",1]'), base64_encode(json_encode([-5, 1, "' OR 1=1 --"]))] as $forged) {
            $answer = $page($forged);
            expect($answer['total'])->toBe(10_000)->and(count($answer['rows']))->toBeLessThanOrEqual(1000);
        }
    });
});
