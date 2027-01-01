<?php

declare(strict_types=1);

use App\Domain\Reports\Exports\ExportWords;
use App\Domain\Reports\Exports\FileColumn;
use App\Domain\Reports\Exports\FileContent;
use App\Domain\Reports\Exports\FileSection;
use App\Domain\Reports\Exports\FileTable;
use App\Domain\Reports\Exports\XlsxWriter;
use Illuminate\Support\Facades\DB;
use Tests\Support\ExportScene;

/*
 | Doc 15 NFR-05 (AC-09): an Excel file of 100,000 rows in at most 60 s, a PDF in at most 30 s — and the memory does not grow
 | with the rows, because the job family has 256 MB.
 */

test('NFR-05, AC-09: the full list of 100,000 rows as Excel ≤ 60 s, every row there, flat memory', function (): void {
    ExportScene::run(function (ExportScene $scene): void {
        DB::connection('pgsql_platform')->insert("INSERT INTO report_facts (id, tenant_id, fact, source_type, source_id, occurred_at, bucket, department_id, queue_id, agent_id, row_hash)
            SELECT gen_random_uuid(), ?, 'ticket.handled', 'fixture', n::text, ?::timestamptz + n * interval '3 seconds', date_trunc('hour', ?::timestamptz + n * interval '3 seconds'), ?, ?, ?, 'x' FROM generate_series(1, 99996) n",
            [$scene->tenant->identifier(), $from = $scene->world->at($scene->world->day(0, '00:00')), $from, $scene->payments, $scene->paymentsQueue, $scene->hana->identifier()]);
        $id = $scene->request(['kind' => 'list', 'key' => 'agent.handled'], 'xlsx');
        memory_reset_peak_usage();
        $before = memory_get_usage();
        // By hand: measure() warms up with a first call, and an export is made once.
        $began = hrtime(true);
        $row = $scene->finish($id);
        $took = (hrtime(true) - $began) / 1e6;
        $stats = ['p50' => $took, 'p99' => $took, 'max' => $took];
        $grown = (memory_get_peak_usage() - $before) / 1_048_576;
        reportBudget('export 100k rows xlsx (NFR-05)', 60_000.0, $stats);
        fwrite(STDERR, sprintf("  [memory] grew by %.1f MB, file %.1f MB\n", $grown, $row->bytes / 1_048_576));

        // four tickets of the scene + 99,996 facts
        expect($row->state)->toBe('done')->and($row->rows)->toBe(100_000)->and($grown)->toBeLessThan(48.0);
        assertBudget('export 100k rows xlsx (NFR-05)', $stats, 60_000.0);

        $pdf = measure(function () use ($scene): void {
            expect($scene->make(['kind' => 'report', 'key' => 'agent'], 'pdf')->state)->toBe('done');
        }, 1);
        reportBudget('export report pdf (NFR-05)', 30_000.0, $pdf);
        assertBudget('export report pdf (NFR-05)', $pdf, 30_000.0);
    });
});

test('the workbook writer alone: ten times the rows, the same memory', function (): void {
    $grew = static function (int $rows): float {
        $table = new FileTable([new FileColumn('at', 'Time', 'datetime'), new FileColumn('name', 'Name'), new FileColumn('n', 'Count', 'count')], static function () use ($rows): Generator {
            $at = new DateTimeImmutable('2026-07-01 08:00', new DateTimeZone('Africa/Addis_Ababa'));
            for ($i = 0; $i < $rows; $i++) {
                yield [$at, 'ሃና ግርማ '.$i, $i];
            }
        });
        $content = new FileContent('Fixture', 'en', 'Marta Gebre', 'EXP-FIXTRE', new DateTimeImmutable('2026-07-01'), [], [new FileSection('Rows', $table)], [], []);
        $file = (string) tempnam(sys_get_temp_dir(), 'xlsx-perf-');
        memory_reset_peak_usage();
        $before = memory_get_usage();
        expect((new XlsxWriter)->write($content, app(ExportWords::class), $file))->toBe($rows);
        $grown = (memory_get_peak_usage() - $before) / 1_048_576;
        unlink($file);

        return $grown;
    };
    $grew(100);
    expect($grew(100_000) - $grew(10_000))->toBeLessThan(2.0);
});
