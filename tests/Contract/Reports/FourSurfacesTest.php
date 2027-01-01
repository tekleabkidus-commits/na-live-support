<?php

declare(strict_types=1);

use App\Domain\Reports\Exports\CellGuard;
use App\Domain\Reports\Pages\ReportBook;
use App\Domain\Reports\Registry\Metric;
use App\Domain\Reports\Registry\MetricRegistry;
use Database\Seeders\Support\GoldenWeek;
use Illuminate\Support\Facades\Storage;
use Tests\Support\GoldenScene;

/*
|--------------------------------------------------------------------------
| Doc 15 AC-01, US-01, §21 — one number, four surfaces
|--------------------------------------------------------------------------
|
| Every number of the dictionary is read where people meet it: the report page, a dashboard, an exported file and the API.
| All four must say what was worked out by hand for the golden week, to the last digit.
|
*/

/** @return list<string> the keys of one family, or all, that have a history */
function goldenKeys(?string $family = null): array
{
    return array_values(array_map(static fn (Metric $m): string => $m->key, array_filter(app(MetricRegistry::class)->all(), static fn (Metric $m): bool => ! $m->live() && ($family === null || $m->family === $family))));
}

/** @return array<string, string> key → what the panels of an answer say as their total */
function numbersOn(array $panels): array
{
    $said = [];
    foreach ($panels as $panel) {
        expect($panel['state'])->toBeIn(['ok', 'empty']);
        foreach ($panel['metrics'] as $metric) {
            if (isset($metric['total'])) {
                $value = $metric['total']['value'];
                $said[$metric['key']] = $value === null ? '' : CellGuard::number($value);
            }
        }
    }

    return $said;
}

it('says the same on the page, on a dashboard, in the file and in the API', function (): void {
    GoldenScene::run(function (GoldenScene $scene): void {
        Storage::fake('media');
        config(['media.disk' => 'media']);
        $ask = ['preset' => 'custom', 'from' => $scene->week->world->day(0, ''), 'to' => $scene->week->world->day(6, ''), 'compare' => 'none'];
        $key = $scene->apiKey();
        $seen = [];

        foreach (ReportBook::families() as $family) {
            // the page: its own doors, all panels
            $page = numbersOn(test()->actingAs($scene->boss, 'staff')->getJson('https://localhost/reports/'.$family.'/panels?'.http_build_query($ask))->assertOk()->json('panels'));
            expect($page)->not->toBe([], $family);

            // a dashboard with every number of the family, four to a widget
            $widgets = [];
            foreach (array_chunk(goldenKeys($family), 4) as $i => $keys) {
                $companions = array_intersect($keys, ['ai.resolution_rate']) === [] ? [] : ['csat.ai.avg', 'ai.reopen_rate'];
                $widgets[] = ['id' => 'w'.$i, 'x' => ($i % 2) * 6, 'y' => intdiv($i, 2) * 5, 'w' => 6, 'h' => 5, 'spec' => ['type' => 'kpi_card', 'metrics' => array_values(array_unique([...$keys, ...$companions]))]];
            }
            $id = test()->postJson('https://localhost/reports/dashboards', ['name' => 'Golden '.$family, 'widgets' => $widgets, 'ask' => $ask])->assertCreated()->json('id');
            $board = numbersOn(test()->getJson('https://localhost/reports/dashboards/'.$id.'/panels?'.http_build_query($ask))->assertOk()->json('panels'));

            // the file of that dashboard
            $file = $scene->fileOf(['kind' => 'dashboard', 'key' => $id], $ask);

            foreach (goldenKeys($family) as $metric) {
                $right = $board[$metric] ?? 'missing';
                $seen[$metric] = true;
                expect(abs((float) $right - (float) GoldenWeek::expected()[$metric]))->toBeLessThan(0.00001, "dashboard {$metric}: {$right}")
                    ->and($file[$metric] ?? null)->toBe($right, "file {$metric}");
                if (isset($page[$metric])) {
                    expect($page[$metric])->toBe($right, "page {$metric}");
                }
                $api = $scene->api($key, $metric, $ask)->assertOk();
                $value = collect($api->json('metrics'))->firstWhere('key', $metric)['total']['value'];
                expect($value === null ? '' : CellGuard::number($value))->toBe($right, "api {$metric}");
            }
            bindTenant($scene->tenant);
        }
        expect(array_keys($seen))->toHaveCount(count(GoldenWeek::expected()));
    });
})->group('golden');
