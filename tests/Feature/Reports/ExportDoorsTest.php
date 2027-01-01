<?php

declare(strict_types=1);

use App\Domain\Reports\Exports\ExportFiles;
use App\Domain\Reports\Exports\ExportMaker;
use App\Domain\Reports\Exports\ExportRights;
use App\Domain\Reports\Exports\ExportStore;
use App\Domain\Reports\Query\ReportViewer;
use App\Domain\Reports\Registry\MetricRegistry;
use App\Jobs\Reports\MakeExport;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\ExportScene;

/*
 | Doc 15 FR-16, SEC-03, EC-10, FS-04, H-29; design B5-I01, I05, I06, I12: asking for a file, what may go wrong, who gets it.
 */

const AGENT = ['kind' => 'report', 'key' => 'agent'];

/** @param array<string, mixed> $body */
function exportDoor(ExportScene $scene, User $user, string $method, string $path, array $body = []): TestResponse
{
    $answer = test()->actingAs($user, 'staff')->json($method, 'https://localhost/reports/'.$path, $body);
    bindTenant($scene->tenant);

    return $answer;
}

test('a request is kept with everything that was asked, audited, and made in the background', function (): void {
    ExportScene::run(function (ExportScene $scene): void {
        $answer = exportDoor($scene, $scene->boss, 'POST', 'exports', ['target' => AGENT, 'format' => 'xlsx', 'language' => 'am', 'ask' => ['preset' => 'last_30_days', 'compare' => 'previous', 'filters' => ['queue' => [$scene->paymentsQueue]]]])->assertStatus(202);
        $id = $answer->json('export.id');
        expect($answer->json('export.state'))->toBe('queued')->and($answer->json('export.chips'))->toHaveCount(3)->and($answer->json('export.chips.2'))->toBe('Payments');
        Queue::assertPushedOn('reports', MakeExport::class, fn (MakeExport $job): bool => $job->exportId === $id && $job->tenantId === $scene->tenant->identifier());

        $row = DB::table('report_exports')->where('id', $id)->first();
        expect(json_decode($row->scope, true))->toEqual(ReportViewer::of($scene->boss)->toArray())->and($row->language)->toBe('am')->and($row->reference)->toMatch('/^EXP-[2-9A-HJ-NP-Z]{6}$/');
        [$audit] = ExportScene::audits('report.export.requested');
        expect($audit['target'])->toBe('report:agent')->and($audit['format'])->toBe('xlsx')->and($audit['params']['ask'])->toEqual(['preset' => 'last_30_days', 'compare' => 'previous', 'filters' => ['queue' => [$scene->paymentsQueue]]])
            ->and($audit['scope']['scope'])->toBe('All')->and($audit['scope']['people'])->toBeTrue()->and($audit['reference'])->toBe($row->reference);

        $done = $scene->finish($id);
        expect($done->state)->toBe('done')->and($done->progress)->toBe(100)->and($done->fileName)->toEndWith('.xlsx')->and(ExportScene::bells('notify.reports.export_ready'))->toBe([$scene->boss->identifier()]);
        $shown = exportDoor($scene, $scene->boss, 'GET', 'exports/list')->assertOk()->json('exports.0');
        expect($shown['there'])->toBeTrue()->and($shown['size'])->toEndWith('KB')->and($shown['until'])->toBeString();
    });
});

test('the frozen scope and the question of a file cannot be changed afterwards, by the database', function (string $column): void {
    ExportScene::run(function (ExportScene $scene) use ($column): void {
        $id = $scene->request(AGENT, 'csv');
        expect(fn () => DB::table('report_exports')->where('id', $id)->update([$column => '{}']))->toThrow(Illuminate\Database\QueryException::class, 'permission denied');
    });
})->with(['scope', 'params']);

test('the dialog says beforehand what goes into the file and what is left out (B5-I01, B5-I04)', function (): void {
    ExportScene::run(function (ExportScene $scene): void {
        $query = http_build_query(['kind' => 'report', 'key' => 'agent', 'preset' => 'custom', 'from' => '2026-07-01', 'to' => '2026-07-31', 'compare' => 'previous', 'filters' => ['queue' => [$scene->paymentsQueue, $scene->depositsQueue]]]);
        $sees = exportDoor($scene, $scene->boss, 'GET', 'exports/preview?'.$query)->assertOk()->json();
        expect($sees['title'])->toBe('Agent report')->and($sees['chips'][0])->toBe('1–31 July 2026')->and($sees['chips'][1])->toBe('vs 31 May – 30 June 2026')->and(explode(', ', $sees['chips'][2]))->toEqualCanonicalizing(['Payments', 'Deposits'])
            ->and($sees['business_hours'])->toBeTrue()->and($sees['left_out'])->toBe([])->and($sees['scope'])->toBe('all departments, individual agent figures included');

        $clerk = ExportScene::person('Clerk', ['reports.view', 'reports.export']);
        $sees = exportDoor($scene, $clerk, 'GET', 'exports/preview?'.$query)->json();
        expect($sees['scope'])->toBe('all departments, no individual agent figures')->and(array_column($sees['left_out'], 'reason'))->each->toBe('restricted')->and(array_column($sees['left_out'], 'title'))->toContain('By agent');
        expect(exportDoor($scene, $scene->boss, 'GET', 'exports/preview?kind=list&key=agent.handled')->json('pdf_rows'))->toBe(500);
    });
});

test('what cannot be exported is refused before anything is kept', function (): void {
    ExportScene::run(function (ExportScene $scene): void {
        $live = array_values(array_filter(app(MetricRegistry::class)->all(), static fn ($metric): bool => $metric->live()))[0]->key;
        foreach ([[['target' => AGENT, 'format' => 'docx'], 'format'], [['target' => ['kind' => 'report', 'key' => 'nothing'], 'format' => 'pdf'], 'invalid'], [['target' => ['kind' => 'list', 'key' => $live], 'format' => 'csv'], 'invalid'],
            [['target' => ['kind' => 'dashboard', 'key' => '0198a000-0000-7000-8000-000000000000'], 'format' => 'csv'], 'target_gone']] as [$body, $reason]) {
            expect(exportDoor($scene, $scene->boss, 'POST', 'exports', $body)->assertStatus(422)->json('reason'))->toBe($reason);
        }
        exportDoor($scene, $scene->boss, 'POST', 'exports', ['target' => AGENT, 'format' => 'csv', 'ask' => ['preset' => 'since_forever']])->assertStatus(422);
        exportDoor($scene, ExportScene::person('Viewer', ['reports.view']), 'POST', 'exports', ['target' => AGENT, 'format' => 'csv'])->assertForbidden();
        // The report of the platform itself is a page for those who see the whole company.
        expect(exportDoor($scene, ExportScene::person('Own', ['reports.view', 'reports.export'], 'Own'), 'POST', 'exports', ['target' => ['kind' => 'report', 'key' => 'platform'], 'format' => 'csv'])->assertStatus(422)->json('reason'))->toBe('target_gone');
        expect(DB::table('report_exports')->count())->toBe(0);
    });
});

test('a right that is lost between the request and the writing refuses the file with a plain reason (EC-10, B5-I12)', function (array $rights, string $reason): void {
    ExportScene::run(function (ExportScene $scene) use ($rights, $reason): void {
        $user = ExportScene::person('Racer', ExportScene::RIGHTS);
        $id = $scene->request(AGENT, 'csv', user: $user);
        $rights === ['off'] ? $user->forceFill(['disabled_at' => now()])->save() : ExportScene::give($user, $rights);

        $row = $scene->finish($id);
        expect($row->state)->toBe('refused')->and($row->failure)->toBe($reason)->and($row->path)->toBeNull()->and(Storage::disk('media')->allFiles())->toBe([])
            ->and(ExportScene::audits('report.export.refused')[0]['reason'])->toBe($reason);
        if ($reason !== 'people') {
            return;
        }
        $shown = exportDoor($scene, $user, 'GET', 'exports/list')->json('exports.0');
        expect($shown['why'])->toContain('individual agent figures')->toContain('checked again at the moment of writing')->and($shown['without_people'])->toBeTrue();
        $next = exportDoor($scene, $user, 'POST', "exports/{$id}/retry", ['without_people' => true])->assertStatus(202)->json('export.id');
        $made = $scene->finish($next);
        expect($made->state)->toBe('done')->and($scene->bytes($made))->not->toContain('ሃና')->toContain('no individual agent figures');
    });
})->with([
    'the right to export' => [['reports.view', 'reports.agents.individual'], 'no_export'],
    'the reports' => [['reports.export'], 'no_view'],
    'people’s figures' => [['reports.view', 'reports.export'], 'people'],
    'the account' => [['off'], 'person_off'],
]);

test('a right that is lost while the file is being written is noticed too: the finished file is thrown away', function (): void {
    ExportScene::run(function (ExportScene $scene): void {
        $user = ExportScene::person('Racer', ExportScene::RIGHTS);
        $id = $scene->request(AGENT, 'csv', user: $user);
        $taken = false;
        DB::connection('pgsql')->beforeExecuting(function (string $sql) use ($user, &$taken): void {
            if (! $taken && str_contains($sql, 'reports_aggregates')) {
                $taken = true;
                ExportScene::give($user, ['reports.view']);
            }
        });
        expect($scene->finish($id)->failure)->toBe('no_export')->and($taken)->toBeTrue()->and(Storage::disk('media')->allFiles())->toBe([]);
    });
});

test('the viewer of a run is what was frozen, cut to what is allowed today: never more than either', function (): void {
    $all = new ReportViewer('u', 'All', [], [], true, true);
    $dept = new ReportViewer('u', 'Dept', ['a', 'b'], [], true, false);
    $less = new ReportViewer('u', 'Dept', ['b', 'c'], [], false, true);
    $team = new ReportViewer('u', 'Team', ['b'], ['t'], true, true);
    expect($all->and($dept)->toArray())->toBe($dept->toArray())->and($dept->and($all)->toArray())->toBe($dept->toArray())
        ->and($dept->and($less)->toArray())->toBe((new ReportViewer('u', 'Dept', ['b'], [], false, false))->toArray())
        ->and((new ReportViewer('u', 'Dept', ['a'], [], true, true))->and($less)->scope)->toBe('None')
        ->and($all->and(new ReportViewer('somebody', 'All', [], [], true, true))->scope)->toBe('None');
    // A team also works in other departments, so both limits stay, and they survive being written down.
    $both = $less->and($team);
    expect($both->toArray())->toBe(['user_id' => 'u', 'scope' => 'Team', 'department_ids' => ['b'], 'team_ids' => ['t'], 'people' => false, 'rg' => true, 'within' => ['user_id' => 'u', 'scope' => 'Dept', 'department_ids' => ['b', 'c'], 'team_ids' => [], 'people' => false, 'rg' => true]])
        ->and(ReportViewer::fromArray($both->toArray())->toArray())->toBe($both->toArray())->and(ExportRights::covers($dept, $team))->toBeFalse()->and(ExportRights::covers($all, $team))->toBeTrue()
        ->and($both->and($team)->toArray())->toBe($both->toArray());
});

test('a file that cannot be made is tried three times, then says so with a reference, and can be asked for again (FS-04, B5-I06)', function (): void {
    ExportScene::run(function (ExportScene $scene): void {
        $id = $scene->request(AGENT, 'pdf');
        config(['media.disk' => 'nowhere']); // the store of the files is away
        $maker = app(ExportMaker::class);
        expect($maker->run($id))->toBe('again')->and(app(ExportStore::class)->find($id)->state)->toBe('queued')
            ->and($maker->run($id))->toBe('again')->and($maker->run($id))->toBe('ended');
        $row = app(ExportStore::class)->find($id);
        expect($row->state)->toBe('failed')->and($row->attempts)->toBe(3)->and($maker->run($id))->toBe('ended')
            ->and(ExportScene::bells('notify.reports.export_failed'))->toBe([$scene->boss->identifier()])->and(ExportScene::audits('report.export.failed')[0])->toMatchArray(['attempts' => 3, 'reference' => $row->reference]);
        $shown = exportDoor($scene, $scene->boss, 'GET', 'exports/list')->json('exports.0');
        expect($shown['reference'])->toBe($row->reference)->and($shown['may_retry'])->toBeTrue()->and($shown['why'])->toContain('three times');

        config(['media.disk' => 'media']);
        $next = exportDoor($scene, $scene->boss, 'POST', "exports/{$id}/retry")->assertStatus(202)->json('export.id');
        expect($next)->not->toBe($id)->and($scene->finish($next)->state)->toBe('done');
    });
});

test('two workers never make the same file; a worker that died is replaced, and after three tries somebody is told', function (): void {
    ExportScene::run(function (ExportScene $scene): void {
        $store = app(ExportStore::class);
        $id = $scene->request(AGENT, 'csv');
        expect($store->take($id)?->attempts)->toBe(1)->and($store->take($id))->toBeNull()->and(app(ExportMaker::class)->run($id))->toBe('busy');
        DB::connection('pgsql_platform')->table('report_exports')->where('id', $id)->update(['started_at' => DB::raw("clock_timestamp() - interval '10 minutes'")]);
        Queue::fake();
        expect($store->rescue())->toBe([]);
        Queue::assertPushed(MakeExport::class, 1);
        expect($store->take($id)?->attempts)->toBe(2);
        DB::connection('pgsql_platform')->table('report_exports')->where('id', $id)->update(['attempts' => 3, 'started_at' => DB::raw("clock_timestamp() - interval '10 minutes'")]);
        expect(runScheduledCommand('reports:run-schedules'))->toBe(0);
        bindTenant($scene->tenant);
        expect($store->find($id)->state)->toBe('failed')->and(ExportScene::bells('notify.reports.export_failed'))->toHaveCount(1);
    });
});

test('only the person who asked gets the file: no colleague, no other company, and nobody after losing the right (SEC-03)', function (): void {
    ExportScene::run(function (ExportScene $scene): void {
        $row = $scene->make(AGENT, 'csv');
        $path = "exports/{$row->id}/file";
        $file = exportDoor($scene, $scene->boss, 'GET', $path)->assertOk();
        expect($file->streamedContent())->toBe($scene->bytes($row))->and($file->headers->get('Cache-Control'))->toContain('no-store')->toContain('private')->and($file->headers->get('X-Content-Type-Options'))->toBe('nosniff')
            ->and($file->headers->get('Content-Disposition'))->toStartWith('attachment; filename="Agent report ');
        [$audit] = ExportScene::audits('report.export.downloaded');
        expect($audit)->toMatchArray(['target' => 'report:agent', 'format' => 'csv', 'reference' => $row->reference])->and($audit['params'])->toEqual($row->params);

        exportDoor($scene, ExportScene::person('Colleague', ExportScene::RIGHTS), 'GET', $path)->assertNotFound();
        exportDoor($scene, ExportScene::person('Colleague', ExportScene::RIGHTS), 'POST', "exports/{$row->id}/retry")->assertNotFound();

        $other = createTenant();
        activateTenant($other);
        commitFixtures();
        $stranger = asTenant($other, fn (): User => ExportScene::person('Stranger', ExportScene::RIGHTS));
        try {
            test()->actingAs($stranger, 'staff')->getJson('https://localhost/reports/'.$path)->assertNotFound();
        } finally {
            cleanupTenants([$other->identifier()]);
        }
        bindTenant($scene->tenant);
        ExportScene::give($scene->boss, ['reports.view']);
        exportDoor($scene, $scene->boss, 'GET', $path)->assertNotFound();
        expect(ExportScene::audits('report.export.downloaded'))->toHaveCount(1);
    });
});

test('after a week the file is gone, the entry stays, and it can be made again', function (): void {
    ExportScene::run(function (ExportScene $scene): void {
        $row = $scene->make(AGENT, 'csv');
        $kept = $scene->make(AGENT, 'csv');
        expect(round(($row->expiresUs - $row->finishedUs) / 86_400_000_000, 3))->toEqual(ExportFiles::DAYS);
        DB::table('report_exports')->where('id', $row->id)->update(['expires_at' => DB::raw("clock_timestamp() - interval '1 second'")]);
        expect(exportDoor($scene, $scene->boss, 'GET', "exports/{$row->id}/file")->assertStatus(410)->json('reason'))->toBe('expired');
        test()->actingAs($scene->boss, 'staff')->get("https://localhost/reports/exports/{$row->id}/file", ['Accept' => 'text/html'])->assertRedirect("/reports/exports?file={$row->id}"); // a click lands on the page
        bindTenant($scene->tenant);
        expect(runScheduledCommand('reports:exports-prune'))->toBe(0);
        bindTenant($scene->tenant);
        expect(Storage::disk('media')->allFiles())->toBe([$kept->path]);
        $shown = collect(exportDoor($scene, $scene->boss, 'GET', 'exports/list')->json('exports'))->firstWhere('id', $row->id);
        expect($shown['state'])->toBe('done')->and($shown['there'])->toBeFalse()->and($shown['may_retry'])->toBeTrue();
    });
});

test('a file can be stopped while it waits, and then it is not made', function (): void {
    ExportScene::run(function (ExportScene $scene): void {
        $id = $scene->request(AGENT, 'csv');
        expect(exportDoor($scene, $scene->boss, 'POST', "exports/{$id}/cancel")->assertOk()->json('export.state'))->toBe('canceled')->and($scene->finish($id)->state)->toBe('canceled')
            ->and(ExportScene::audits('report.export.canceled'))->toHaveCount(1);
        expect(exportDoor($scene, $scene->boss, 'POST', "exports/{$id}/cancel")->assertStatus(422)->json('reason'))->toBe('finished');
    });
});

test('a file name holds nothing that a path or a header could trip over', function (string $title, string $name): void {
    expect(ExportFiles::name($title, '2026-07-01', '2026-07-31', 'pdf'))->toBe($name);
})->with([
    ['Agent report', 'Agent report 2026-07-01 - 2026-07-31.pdf'], ["../../etc/passwd\r\nX: 1", 'etc passwd X 1 2026-07-01 - 2026-07-31.pdf'], ['የሠራተኛ ሪፖርት "ሀ"', 'የሠራተኛ ሪፖርት ሀ 2026-07-01 - 2026-07-31.pdf'], ['///', 'report 2026-07-01 - 2026-07-31.pdf'],
]);

test('the page of files opens for whoever may see reports, with their own files only', function (): void {
    ExportScene::run(function (ExportScene $scene): void {
        $scene->make(AGENT, 'csv');
        test()->actingAs($scene->boss, 'staff')->get('https://localhost/reports/exports')->assertOk()->assertInertia(fn ($page) => $page->component('Reports/Exports', shouldExist: false)->has('exports', 1)->where('can', ['reports.export' => true, 'reports.schedule' => true])->where('days', 7));
        bindTenant($scene->tenant);
        $viewer = ExportScene::person('Viewer', ['reports.view']);
        test()->actingAs($viewer, 'staff')->get('https://localhost/reports/exports')->assertOk()->assertInertia(fn ($page) => $page->has('exports', 0)->where('can', ['reports.export' => false, 'reports.schedule' => false]));
        bindTenant($scene->tenant);
        $this->actingAs(ExportScene::person('Agent', ['tickets.view']), 'staff')->get('https://localhost/reports/exports')->assertForbidden();
    });
});
