<?php

declare(strict_types=1);

use App\Domain\Reports\Query\MetricQuery;
use App\Domain\Reports\Query\ReportFilters;
use App\Domain\Reports\Registry\Metric;
use App\Domain\Reports\Registry\MetricRegistry;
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
