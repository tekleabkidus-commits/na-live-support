<?php

declare(strict_types=1);

use App\Domain\Reports\Query\MetricQuery;
use App\Domain\Reports\Query\MetricRow;
use App\Domain\Reports\Query\ReportFilters;
use App\Domain\Reports\Query\ReportRange;
use App\Domain\Reports\Registry\Metric;
use App\Domain\Reports\Registry\MetricRegistry;
use App\Domain\Reports\Store\Aggregator;
use Database\Seeders\Support\GoldenWeek;
use Tests\Support\GoldenScene;

/*
|--------------------------------------------------------------------------
| Doc 15 T-08, BR-01 — one exact value for every number of the dictionary
|--------------------------------------------------------------------------
|
| The golden week (database/seeders/Support/GoldenWeek.php) is small enough to be added up by hand; `expected()` is that
| paper. A number that is added to the dictionary without an answer here fails, and so does an answer nobody asks for.
|
*/

it('gives every number of the dictionary its exact value over the golden week', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        $query = app(MetricQuery::class);
        $wrong = [];
        foreach (GoldenWeek::expected() as $key => $value) {
            $got = $query->total($key, $scene->range(), ReportFilters::none(), $scene->viewer())->value;
            $near = $got === null || $value === null ? $got === $value : abs((float) $got - (float) $value) < 0.00001;
            if (! $near) {
                $wrong[$key] = ['expected' => $value, 'got' => $got];
            }
        }

        expect($wrong)->toBe([]);
    });
})->group('golden');

it('says the same day by day when whole closed months are asked for (NFR-01)', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        app(Aggregator::class)->closeMonths(); // from here on a closed month is answered from its own row
        $query = app(MetricQuery::class);
        $week = $scene->range();
        $months = ReportRange::preset('custom', $scene->week->world->zone, $query->now(), $week->start->modify('first day of this month')->format('Y-m-d'), $week->end->modify('-1 second')->modify('last day of this month')->format('Y-m-d'));
        $bare = static fn (array $rows): array => array_column(array_map(static fn (MetricRow $row): array => [(string) $row->at, $row->value === null ? null : round($row->value, 5)], $rows), 1, 0);
        $busy = $odd = [];
        foreach (array_keys(GoldenWeek::expected()) as $key) {
            $short = $bare($query->series($key, $week, 'day', ReportFilters::none(), $scene->viewer()));
            $long = $bare($query->series($key, $months, 'day', ReportFilters::none(), $scene->viewer()));
            if (array_intersect_key($long, $short) !== $short) {
                $odd[$key] = ['week' => $short, 'month' => array_intersect_key($long, $short)];
            }
            $busy[] = count(array_filter($short)) > 1 ? $key : null;
            foreach ($query->series($key, $months, 'month', ReportFilters::none(), $scene->viewer()) as $row) {
                $from = new DateTimeImmutable((string) $row->at);
                $one = ReportRange::preset('custom', $scene->week->world->zone, $query->now(), $from->format('Y-m-d'), $from->format('Y-m-t'));
                expect($row->value)->toEqualWithDelta($query->total($key, $one, ReportFilters::none(), $scene->viewer())->value, 0.00001, $key.' by the month');
            }
        }

        expect($odd)->toBe([])->and(count(array_filter($busy)))->toBeGreaterThan(40); // enough numbers on more than one day to mean something
    });
})->group('golden');

it('knows an answer for every number, and no answer without a number', function (): void {
    $history = array_values(array_map(static fn (Metric $metric): string => $metric->key, array_filter(app(MetricRegistry::class)->all(), static fn (Metric $metric): bool => ! $metric->live())));
    $answers = array_keys(GoldenWeek::expected());
    sort($history);
    sort($answers);

    expect($answers)->toBe($history);
});

it('names for every number the test that proves it, and that test exists', function (): void {
    foreach (app(MetricRegistry::class)->all() as $metric) {
        expect($metric->fixtures)->not->toBe([], $metric->key);
        foreach ($metric->fixtures as $file) {
            expect(is_file(base_path($file)))->toBeTrue("{$metric->key}: {$file}");
        }
    }
});

it('has words in both languages for every number, every way to cut it and every note', function (): void {
    foreach (['en', 'am'] as $language) {
        app()->setLocale($language);
        foreach (app(MetricRegistry::class)->all() as $metric) {
            $words = trans('reports.metric.'.$metric->slug());
            expect($words)->toBeArray($metric->key);
            foreach (['label', 'formula', 'counts', ...($metric->per === null ? [] : ['of', 'per'])] as $word) {
                expect($words[$word] ?? '')->not->toBe('', "{$language} {$metric->key} {$word}");
            }
            foreach ([...array_map(static fn (string $d): string => 'dimension.'.$d, $metric->dimensions), ...array_map(static fn (string $n): string => 'note.'.$n, $metric->notes), 'how.'.$metric->aggregation, 'how_sentence.'.$metric->aggregation] as $word) {
                expect(trans()->has('reports.'.$word, $language, false))->toBeTrue("{$language} {$word}");
            }
        }
    }
});
