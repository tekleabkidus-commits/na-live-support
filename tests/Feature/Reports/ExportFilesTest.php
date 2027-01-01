<?php

declare(strict_types=1);

use App\Domain\Reports\Exports\CellGuard;
use App\Domain\Reports\Pages\ReportBook;
use App\Domain\Reports\Query\PanelReader;
use App\Domain\Reports\Query\ReportViewer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ExportScene;

/*
 | Doc 15 FR-16, SEC-01, SEC-02, SEC-03, BR-03, BR-04, EC-07, R-05, AC-04, AC-05; design B5-I02 … I04: what stands in a file.
 | The numbers of a file are the numbers of the page for the same question, to the last digit.
 */

/** @return array{0: array<string, mixed>, 1: array<string, mixed>} a table panel and the row of one name, as the page gets them */
function pageRow(ExportScene $scene, string $panel, string $label, ?App\Domain\Reports\Query\ReportAsk $ask = null): array
{
    $ask ??= $scene->ask();
    $answer = app(PanelReader::class)->read(app(ReportBook::class)->panel('agent', $panel), $ask->range, $ask->filters, ReportViewer::of($scene->boss), 'en', $ask->compare);
    foreach ($answer['rows'] as $row) {
        if ($row['group'][0]['label'] === $label) {
            return [$answer, $row];
        }
    }
    throw new RuntimeException('no such row');
}

/** @param list<list<string>> $csv */
function csvTable(array $csv, string $title): array
{
    $at = array_search(['# '.$title], $csv, true);
    expect($at)->not->toBeFalse($title);
    $rows = [];
    for ($i = $at + 1; $csv[$i] !== [''] && ! str_starts_with($csv[$i][0], '# '); $i++) {
        $rows[] = $csv[$i];
    }

    return $rows;
}

test('CSV: two header rows, and every number of the agent table is the number of the page', function (): void {
    ExportScene::run(function (ExportScene $scene): void {
        $row = $scene->make(['kind' => 'report', 'key' => 'agent'], 'csv');
        expect($row->state)->toBe('done')->and(substr($scene->bytes($row), 0, 3))->toBe("\xEF\xBB\xBF");

        $table = csvTable($scene->csv($row), __('reports_pages.page.agent.by_agent.title'));
        [$page, $hana] = pageRow($scene, 'by_agent', 'ሃና ግርማ');
        $keys = array_column($page['metrics'], 'key');
        expect($table[0])->toBe(['agent', ...$keys]) // R-05: dictionary keys first
            ->and($table[1][0])->toBe('Agent')
            ->and($table[1][1])->toBe($page['metrics'][0]['full_label']);
        $mine = array_values(array_filter($table, static fn (array $line): bool => $line[0] === 'ሃና ግርማ'))[0];
        foreach ($keys as $i => $key) {
            expect($mine[$i + 1])->toBe(($value = $hana['cells'][$key]['value'] ?? null) === null ? '' : CellGuard::number($value), $key);
        }
        expect($mine[1 + array_search('agent.handled', $keys, true)])->toBe('3')
            ->and($mine[1 + array_search('tickets.frt_bh.median', $keys, true)])->toBe('120')
            ->and($table[count($table) - 1][0])->toBe('Total')->and($table[count($table) - 1][1])->toBe('4');
    });
});

test('Excel: numbers are numbers, days are days, and the same values as on the page', function (): void {
    ExportScene::run(function (ExportScene $scene): void {
        $book = $scene->xlsx($scene->make(['kind' => 'report', 'key' => 'agent'], 'xlsx', $scene->ask(['compare' => 'previous'])));
        expect(array_keys($book)[0])->toBe('About this file');
        $sheet = $book[__('reports_pages.page.agent.by_agent.title')];
        [$page, $hana] = pageRow($scene, 'by_agent', 'ሃና ግርማ', $scene->ask(['compare' => 'previous']));
        $letter = static fn (string $key): string => (string) array_search($key, array_map(static fn (array $cell): string => $cell['v'], $sheet[1]), true);
        $line = array_values(array_filter($sheet, static fn (array $cells): bool => ($cells['A']['v'] ?? '') === 'ሃና ግርማ'))[0];

        expect($sheet[1]['A'])->toBe(['t' => 'inlineStr', 'v' => 'agent'])->and($letter('agent.handled'))->toBe('B')->and($letter('agent.handled:change'))->toBe('C')
            ->and($line['B'])->toBe(['t' => 'n', 'v' => '3'])->and($line['C'])->toBe(['t' => 'inlineStr', 'v' => 'new'])
            ->and($line[$letter('tickets.frt_bh.median')])->toBe(['t' => 'n', 'v' => CellGuard::number($hana['cells']['tickets.frt_bh.median']['value'])]);

        // Monday of the scene as an Excel day, and its median first reply of 60 s
        $chart = $book[__('reports_pages.page.agent.frt.title')];
        $serial = (string) ((new DateTimeImmutable($scene->world->day(0, ''), new DateTimeZone('UTC')))->getTimestamp() / 86400 + 25569);
        expect($chart[1])->toBe(['A' => ['t' => 'inlineStr', 'v' => 'time'], 'B' => ['t' => 'inlineStr', 'v' => 'tickets.frt_bh.median'], 'C' => ['t' => 'inlineStr', 'v' => 'tickets.frt_bh.median:before']])
            ->and($chart[3])->toBe(['A' => ['t' => 'n', 'v' => $serial], 'B' => ['t' => 'n', 'v' => '60']]) // the week before has no number: an empty cell, not a zero
            ->and($chart[2]['B']['v'])->toEndWith('(s)');
    });
});

test('PDF: the numbers, the stamp, the watermark and Amharic can be read', function (): void {
    ExportScene::run(function (ExportScene $scene): void {
        $row = $scene->make(['kind' => 'report', 'key' => 'agent'], 'pdf');
        expect($row->state)->toBe('done')->and(substr($scene->bytes($row), 0, 5))->toBe('%PDF-')->and($scene->bytes($row))->toContain('NotoSansEthiopic')->toContain('Helvetica');
        $text = $scene->pdf($row);
        if ($text === null) {
            return; // no reader on this machine: the other formats prove the numbers
        }
        expect($text)->toContain('Agent report')->toContain('Marta Gebre')->toContain($row->reference)->toContain('Spam and test traffic excluded')
            ->toContain('Africa/Addis_Ababa (EAT)')->toContain('all departments, individual agent figures included')
            ->toContain('ሃና ግርማ')->toContain('2m 30s') // the median of 60, 120, 180 and 600 s
            ->toMatch('/1 ?\/ ?\d/');
    });
});

test('every format says range, comparison, filters, zone, scope, who, when, the check and the dictionary versions', function (string $format): void {
    ExportScene::run(function (ExportScene $scene) use ($format): void {
        $row = $scene->make(['kind' => 'report', 'key' => 'agent'], $format, $scene->ask(['compare' => 'previous', 'filters' => ['queue' => [$scene->depositsQueue]]]));
        $all = $format === 'csv' ? substr($scene->bytes($row), 3) : json_encode($scene->xlsx($row)['About this file'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $first = (new DateTimeImmutable($scene->world->day(0, '')))->format('j');
        expect($all)->toContain('Period')->toContain('Compared with')->toContain('Deposits')->toContain('Africa/Addis_Ababa (EAT)')->toContain('all departments')->toContain('Marta Gebre')
            ->toContain($row->reference)->toContain('figures not checked yet')->toContain('Spam and test traffic excluded')->toContain('tickets.frt_bh.median')->toContain('version 1')
            ->toMatch('/'.$first.'(–| )/');
    });
})->with(['csv', 'xlsx']);

test('a name that looks like a formula stays a text in every format (R-05)', function (): void {
    ExportScene::run(function (ExportScene $scene): void {
        $csv = csvTable($scene->csv($scene->make(['kind' => 'report', 'key' => 'agent'], 'csv')), __('reports_pages.page.agent.by_agent.title'));
        expect(array_column($csv, 0))->toContain("'".ExportScene::TRICK)->not->toContain(ExportScene::TRICK);

        foreach ($scene->xlsx($scene->make(['kind' => 'report', 'key' => 'agent'], 'xlsx')) as $sheet) {
            foreach ($sheet as $cells) {
                foreach ($cells as $cell) {
                    expect($cell['t'])->not->toBe('f');
                }
            }
        }
        $list = $scene->xlsx($scene->make(['kind' => 'list', 'key' => 'agent.handled'], 'xlsx'));
        expect(json_encode($list))->toContain('+1+1')->toContain('HYPERLINK');
    });
});

test('cells that a spreadsheet would run are found, and nothing else is changed', function (string $text, bool $dangerous): void {
    expect(CellGuard::dangerous($text))->toBe($dangerous)->and(CellGuard::csv($text))->toBe(($dangerous ? "'" : '').$text);
})->with([['=1+1', true], ['+251-900001234', true], ['-5', true], ['@SUM(A1)', true], ["\t=1", true], [' =1', true], ['Sara', false], ['a=b', false], ['ሃና', false], ['', false]]);

test('without the right to people’s figures the file has no person in it, and says what is missing (BR-04, SEC-02, AC-04)', function (string $format): void {
    ExportScene::run(function (ExportScene $scene) use ($format): void {
        $clerk = ExportScene::person('Clerk', ['reports.view', 'reports.export', 'tickets.view']);
        foreach ([['kind' => 'report', 'key' => 'agent'], ['kind' => 'list', 'key' => 'agent.handled']] as $target) {
            $row = $scene->make($target, $format, user: $clerk);
            expect($row->state)->toBe('done');
            $all = $format === 'csv' ? $scene->bytes($row) : ($format === 'xlsx' ? json_encode($scene->xlsx($row), JSON_UNESCAPED_UNICODE) : (string) $scene->pdf($row));
            expect($all)->not->toContain('ሃና')->not->toContain('HYPERLINK')->toContain('no individual agent figures');
            if ($target['kind'] === 'report') {
                expect(array_column($row->skipped, 'reason'))->toContain('restricted')->and($all)->toContain('By agent');
            }
        }
    });
})->with(['csv', 'xlsx', 'pdf']);

test('a live figure is never in a file, and the file names what was left out (BR-03, AC-05, B5-I04)', function (string $format): void {
    ExportScene::run(function (ExportScene $scene) use ($format): void {
        $live = array_values(array_filter(app(App\Domain\Reports\Registry\MetricRegistry::class)->all(), static fn ($metric): bool => $metric->live()))[0];
        $id = (string) Str::uuid7();
        DB::table('report_dashboards')->insert(['id' => $id, 'tenant_id' => $scene->tenant->identifier(), 'owner_id' => $scene->boss->identifier(), 'name' => 'Night board', 'widgets' => json_encode([
            ['id' => 'a', 'x' => 0, 'y' => 0, 'w' => 3, 'h' => 2, 'spec' => ['type' => 'kpi_card', 'metrics' => [$live->key], 'title' => 'Waiting']],
            ['id' => 'b', 'x' => 3, 'y' => 0, 'w' => 3, 'h' => 2, 'spec' => ['type' => 'activity_feed', 'title' => 'Alerts']],
            ['id' => 'c', 'x' => 0, 'y' => 2, 'w' => 6, 'h' => 4, 'spec' => ['type' => 'table', 'metrics' => ['agent.handled'], 'by' => ['queue'], 'title' => 'Per queue']],
        ])]);
        $row = $scene->make(['kind' => 'dashboard', 'key' => $id], $format);
        expect($row->state)->toBe('done')->and(array_map(static fn (array $one): array => [$one['title'], $one['reason']], $row->skipped))->toBe([['Waiting', 'live'], ['Alerts', 'live']]);
        if ($format === 'csv') {
            $csv = $scene->csv($row);
            expect($csv[0])->toBe(['queue', 'agent.handled'])->and($csv)->toContain(['Payments', '3'])->toContain(['Deposits', '1']);
            foreach ($csv as $line) {
                expect($line)->not->toContain($live->key);
            }
            expect($scene->bytes($row))->toContain('Waiting')->toContain('it would be wrong the moment the file was opened');
        } else {
            $book = $scene->xlsx($row);
            expect(array_keys($book))->toBe(['About this file', 'Per queue'])->and(json_encode($book['About this file']))->toContain('Waiting')->not->toContain($live->key);
        }
    });
})->with(['csv', 'xlsx']);

test('the full list behind a number has as many lines as the number says, with the agent and the time of the company (EC-07, B5-F16)', function (): void {
    ExportScene::run(function (ExportScene $scene): void {
        $csv = $scene->csv($scene->make(['kind' => 'list', 'key' => 'agent.handled'], 'csv'));
        $keys = $csv[0];
        $lines = array_slice($csv, 2, 4);
        expect($keys[0])->toBe('at')->and($keys)->toContain('agent')->and($csv[6])->toBe([''])
            ->and(array_unique(array_column($lines, (int) array_search('agent', $keys, true))))->toHaveCount(2)
            ->and(array_column($lines, (int) array_search('subject', $keys, true)))->toContain("'+1+1");
        $monday = array_values(array_filter($lines, static fn (array $line): bool => str_contains($line[(int) array_search('subject', $keys, true)], 'ticket 0')))[0];
        expect($monday[0])->toStartWith($scene->world->day(0, '').' ');
    });
});

test('somebody who sees one department gets that department only, and the file says so (SEC-01)', function (): void {
    ExportScene::run(function (ExportScene $scene): void {
        $lead = ExportScene::person('Lead', ['reports.view', 'reports.export', 'reports.agents.individual'], 'Dept');
        DB::table('user_departments')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $scene->tenant->identifier(), 'user_id' => $lead->identifier(), 'department_id' => $scene->deposits, 'kind' => 'direct']);
        app(App\Support\Rbac\CapabilityCacheInvalidator::class)->forgetUser($lead);
        $row = $scene->make(['kind' => 'report', 'key' => 'agent'], 'csv', user: $lead);
        $table = csvTable($scene->csv($row), __('reports_pages.page.agent.by_agent.title'));
        expect($table[count($table) - 1][1])->toBe('1')->and($scene->bytes($row))->toContain('departments: Deposits')->not->toContain('ሃና');
    });
});

test('the file is written in the language that was asked for', function (): void {
    ExportScene::run(function (ExportScene $scene): void {
        $row = $scene->make(['kind' => 'report', 'key' => 'agent'], 'csv', language: 'am');
        expect($scene->bytes($row))->toContain(trans('reports_exports.file.about', [], 'am'))->toContain('ሁሉም ክፍሎች')->not->toContain('About this file')->and(app()->getLocale())->toBe('en');
    });
});

test('a board on paper: single numbers stand beside each other, each says its target in words, and a deleted filter is named (B5-H05, B5-I02, EC-11)', function (string $format): void {
    ExportScene::run(function (ExportScene $scene) use ($format): void {
        [, $promotions] = $scene->world->department('Promotions', 4);
        DB::connection('pgsql_platform')->table('queues')->where('id', $promotions)->update(['deleted_at' => $scene->world->at($scene->world->day(1))]);
        $bands = ['targets' => [['upto' => 240, 'tone' => 'good', 'text' => 'on target'], ['upto' => null, 'tone' => 'bad', 'text' => 'target missed']]];
        $id = (string) Str::uuid7();
        DB::table('report_dashboards')->insert(['id' => $id, 'tenant_id' => $scene->tenant->identifier(), 'owner_id' => $scene->boss->identifier(), 'name' => 'Monthly board', 'widgets' => json_encode([
            ['id' => 'a', 'x' => 0, 'y' => 0, 'w' => 3, 'h' => 2, 'spec' => ['type' => 'kpi_card', 'metrics' => ['tickets.frt_bh.median'], 'title' => 'First answer', 'options' => $bands]],
            ['id' => 'b', 'x' => 3, 'y' => 0, 'w' => 3, 'h' => 2, 'spec' => ['type' => 'kpi_card', 'metrics' => ['tickets.created'], 'title' => 'New tickets']],
            ['id' => 'c', 'x' => 6, 'y' => 0, 'w' => 3, 'h' => 2, 'spec' => ['type' => 'kpi_card', 'metrics' => ['tickets.created'], 'title' => 'Promotions only', 'filters' => ['queue' => [$promotions]]]],
        ])]);
        $row = $scene->make(['kind' => 'dashboard', 'key' => $id], $format);
        expect($row->state)->toBe('done')->and($row->skipped)->toBe([]);
        $gone = trans('reports_exports.file.gone_filter', ['names' => 'Promotions'], 'en');
        $text = $format === 'csv' ? $scene->bytes($row) : $scene->pdf($row);
        if ($text === null) {
            return; // no reader on this machine
        }
        expect(preg_replace('/\s+/', ' ', $text))->toContain('New tickets')->toContain($format === 'csv' ? $gone : 'Promotions, which was deleted');
        if ($format === 'pdf') {
            expect($text)->toContain('on target')->not->toContain('target missed') // the median is 150 s
                ->and($text)->toMatch('/First answer +New tickets +Promotions only/i'); // one line of the page: one row of cards
        }
    });
})->with(['csv', 'pdf']);
