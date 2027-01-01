<?php

declare(strict_types=1);

use App\Domain\Reports\Exports\ExportFiles;
use App\Domain\Reports\Exports\ExportMaker;
use App\Domain\Reports\Exports\ExportStore;
use App\Domain\Reports\Query\ReportViewer;
use App\Domain\Reports\Schedules\ScheduleStore;
use App\Domain\Reports\Schedules\ScheduleWriter;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ExportScene;

/*
|--------------------------------------------------------------------------
| Doc 15 SEC-03, BR-04, EC-10, FR-16, FS-04 — a right that is gone is gone for the files too
|--------------------------------------------------------------------------
*/

const LIST_OF_ALL = ['kind' => 'list', 'key' => 'tickets.created', 'side' => 'value'];

/** Marta becomes a lead of Payments: same rights, one department instead of the company. */
function makeLeadOfPayments(ExportScene $scene, array $rights = ExportScene::RIGHTS): void
{
    DB::connection('pgsql_platform')->table('user_departments')->insertOrIgnore(['id' => (string) Str::uuid7(), 'tenant_id' => $scene->tenant->identifier(), 'user_id' => $scene->boss->identifier(), 'department_id' => $scene->payments, 'kind' => 'direct']);
    ExportScene::give($scene->boss, $rights, 'Dept');
}

/** Does something once, at the moment the file is written and not yet stored. */
function whileStoring(Closure $do): void
{
    $done = false;
    DB::listen(function (QueryExecuted $query) use (&$done, $do): void {
        if (! $done && str_starts_with($query->sql, 'UPDATE report_exports SET progress') && $query->bindings[0] === 90) {
            $done = true;
            $do();
        }
    });
}

it('writes a list once more when an erasure went over the copies while it was written (Doc 17 FR-15)', function (): void {
    ExportScene::run(function (ExportScene $scene): void {
        $id = $scene->request(LIST_OF_ALL, 'csv');
        whileStoring(function () use ($scene): void {
            $platform = DB::connection('pgsql_platform');
            $customer = $platform->table('customers')->where('tenant_id', $scene->tenant->identifier())->value('id');
            $platform->table('erasure_requests')->insert(['id' => $request = (string) Str::uuid7(), 'tenant_id' => $scene->tenant->identifier(), 'customer_id' => $customer, 'reference' => 'ER-FIXTURE', 'source' => 'customer_request', 'scope' => 'full', 'notes' => 'fixture', 'status' => 'requested', 'requested_by' => $scene->boss->identifier(), 'requested_by_label' => 'Fixture']);
            $platform->table('erasure_stages')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $scene->tenant->identifier(), 'erasure_request_id' => $request, 'stage' => 'copies', 'position' => 11, 'started_at' => DB::raw('clock_timestamp()')]);
        });
        expect(app(ExportMaker::class)->run($id))->toBe('again');
        $row = app(ExportStore::class)->find($id);
        expect($row->state)->toBe('queued')->and($row->path)->not->toBeNull()->and(Storage::disk('media')->allFiles('t/'.$scene->tenant->identifier()))->toBe([]);

        expect(app(ExportMaker::class)->run($id))->toBe('done')->and($scene->bytes(app(ExportStore::class)->find($id)))->not->toBe('');
    });
});

it('gives no file with the whole company in it to somebody who lost the company while it was written (EC-10)', function (): void {
    ExportScene::run(function (ExportScene $scene): void {
        $id = $scene->request(LIST_OF_ALL, 'csv');
        whileStoring(fn () => makeLeadOfPayments($scene));
        app(ExportMaker::class)->run($id);
        $row = app(ExportStore::class)->find($id);
        expect(ReportViewer::of($scene->boss->fresh())->scope)->toBe('Dept')->and($row->state)->toBe('queued')->and($row->path)->toBeNull();

        app(ExportMaker::class)->run($id); // the next try, with what they may see now
        $row = app(ExportStore::class)->find($id);
        expect($row->state)->toBe('done')->and($row->writtenWith->scope)->toBe('Dept')->and($row->viewer->scope)->toBe('All')
            ->and($scene->bytes($row))->toContain('Payments')->not->toContain('Deposits');
        // It was written with less than was asked for, so the door lets its reader in.
        $this->actingAs($scene->boss->fresh(), 'staff');
        $this->get('https://localhost/reports/exports/'.$id.'/file')->assertOk();
    });
});

it('does not hand out a stored file that holds more than its reader may see today (SEC-03, BR-04)', function (bool $people): void {
    ExportScene::run(function (ExportScene $scene) use ($people): void {
        $row = $scene->make($people ? ['kind' => 'list', 'key' => 'tickets.resolved', 'side' => 'value'] : LIST_OF_ALL, 'csv');
        expect($scene->bytes($row))->toContain($people ? 'Sara' : 'Deposits');
        $rights = $people ? array_values(array_diff(ExportScene::RIGHTS, ['reports.agents.individual'])) : ExportScene::RIGHTS;
        $people ? ExportScene::give($scene->boss, $rights) : makeLeadOfPayments($scene);
        $this->actingAs($scene->boss->fresh(), 'staff');
        $list = $this->getJson('https://localhost/reports/data/list?'.http_build_query(['metric' => 'tickets.created', 'preset' => 'custom', 'from' => $scene->world->day(0, ''), 'to' => $scene->world->day(6, '')]))->assertOk();
        bindTenant($scene->tenant);
        expect($list->getContent())->not->toContain($people ? 'agent":"' : 'Deposits');
        $file = $this->getJson('https://localhost/reports/exports/'.$row->id.'/file');
        bindTenant($scene->tenant);
        expect($file->getStatusCode())->toBe(403);
        $mine = static fn (array $answer): array => array_values(array_filter($answer['exports'], static fn (array $item): bool => $item['id'] === $row->id))[0];
        $item = $mine($this->getJson('https://localhost/reports/exports/list')->assertOk()->json());
        bindTenant($scene->tenant);
        expect($item['narrowed'])->toBeTrue()->and($item['there'])->toBeFalse();

        ExportScene::give($scene->boss, ExportScene::RIGHTS); // the right comes back, and the file with it
        $this->actingAs($scene->boss->fresh(), 'staff');
        $this->get('https://localhost/reports/exports/'.$row->id.'/file')->assertOk();
        bindTenant($scene->tenant);
    });
})->with(['sees one department now' => false, 'may not see people’s figures now' => true]);

it('leaves no file behind that nobody can find (FR-16)', function (): void {
    ExportScene::run(function (ExportScene $scene): void {
        $id = $scene->request(LIST_OF_ALL, 'csv');
        whileStoring(fn () => app(ExportStore::class)->cancel(app(ExportStore::class)->find($id), $scene->boss));
        app(ExportMaker::class)->run($id);
        expect(app(ExportStore::class)->find($id)->state)->toBe('canceled')->and(app(ExportStore::class)->find($id)->path)->toBeNull();
        app(ExportFiles::class)->prune();
        expect(Storage::disk('media')->allFiles('t/'.$scene->tenant->identifier()))->toBe([]);
    });
});

it('throws the file away when its export is stopped while it is being stored (FR-16)', function (): void {
    ExportScene::run(function (ExportScene $scene): void {
        $id = $scene->request(LIST_OF_ALL, 'csv');
        $store = app(ExportStore::class);
        $stopped = false;
        DB::listen(function (QueryExecuted $query) use (&$stopped, $store, $id, $scene): void {
            if (! $stopped && str_starts_with($query->sql, 'UPDATE report_exports SET path = ?')) {
                $stopped = true;
                $store->cancel($store->find($id), $scene->boss);
            }
        });
        app(ExportMaker::class)->run($id);

        expect($stopped)->toBeTrue()->and($store->find($id)->state)->toBe('canceled')->and(Storage::disk('media')->allFiles('t/'.$scene->tenant->identifier()))->toBe([]);
    });
});

it('deletes what a worker left behind when it died between storing and saying so (FR-16)', function (): void {
    ExportScene::run(function (ExportScene $scene): void {
        $id = $scene->request(LIST_OF_ALL, 'csv');
        DB::connection('pgsql_platform')->table('report_exports')->where('id', $id)->update(['state' => 'running', 'started_at' => DB::raw('clock_timestamp()')]);
        $path = app(ExportFiles::class)->place($id, 'csv');
        app(ExportStore::class)->place($id, $path);
        Storage::disk('media')->put($path, 'half a story');
        DB::connection('pgsql_platform')->table('report_exports')->where('id', $id)->update(['state' => 'failed', 'finished_at' => DB::raw("clock_timestamp() - interval '61 minutes'")]);

        expect(app(ExportFiles::class)->prune())->toBe(1)->and(Storage::disk('media')->allFiles('t/'.$scene->tenant->identifier()))->toBe([])->and(app(ExportStore::class)->find($id)->path)->toBeNull();
    });
});

it('writes down a due time that somebody’s edit moved away (FS-04)', function (): void {
    ExportScene::run(function (ExportScene $scene): void {
        $input = ['name' => 'Monday', 'target' => ['kind' => 'report', 'key' => 'agent'], 'ask' => ['preset' => 'last_7_days'], 'format' => 'csv', 'cadence' => 'daily', 'time' => '08:00', 'recipients' => ['users' => [$scene->boss->identifier()], 'roles' => []]];
        $id = app(ScheduleWriter::class)->create($scene->boss, $input);
        ExportScene::fallsDue($id); // due, and the run of this minute has not come yet
        app(ScheduleWriter::class)->update($scene->boss, app(ScheduleStore::class)->find($id), ['name' => 'Monday report'] + $input);
        expect(DB::table('report_deliveries')->where('schedule_id', $id)->count() + DB::table('report_exports')->where('schedule_id', $id)->count())->toBe(1);
    });
});
