<?php

declare(strict_types=1);

use App\Domain\Audit\Chain\ReportSigner;
use App\Domain\Audit\Exports\AuditExports;
use App\Jobs\Audit\RunAuditExport;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/AuditSupport.php';

/*
| Doc 17 FR-17, SEC-03, BR-02, AC-07, US-01, SS-01: what leaves the audit log, sealed and recorded.
*/

beforeEach(function (): void {
    Storage::fake(config()->string('media.disk'));
});

/** @return array<string, string> the files of a finished export */
function exportFiles(Tenant $tenant, string $id): array
{
    $path = tempnam(sys_get_temp_dir(), 'test-');
    file_put_contents($path, (string) Storage::disk(config()->string('media.disk'))->get(AuditExports::storageKey($tenant->identifier(), $id)));
    $zip = new ZipArchive;
    $zip->open($path);
    $files = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $files[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
    }
    $zip->close();
    unlink($path);

    return $files;
}

it('FR-17/SEC-03: an export of filters holds exactly their entries, a watermark in each file, the parameters and the checksums, and the entry names the manifest', function (): void {
    [$tenant, $officer] = auditReader(['audit.view', 'audit.export'], 'Hana Fixture');
    $sara = User::factory()->create(['name' => 'Sara Fixture']);
    auditEntry('rbac.role.updated', ['name' => '=HYPERLINK("x")', 'reason' => '=1+1', 'old' => ['name' => 'ማታ'], 'new' => ['name' => 'Night']], $sara, $sara->role_id, 'role');
    auditEntry('ticket.assigned');

    $id = auditDoor($tenant, $officer, 'POST', 'audit/exports', ['source' => 'filters', 'formats' => ['csv', 'pdf'], 'filters' => ['module' => 'rbac']])->assertStatus(202)->json('id');
    $files = exportFiles($tenant, $id);
    expect(array_keys($files))->toEqualCanonicalizing(['entries.csv', 'parameters.json', 'report.html', 'report.pdf', 'manifest.json']);

    $rows = array_map(static fn (string $line): array => str_getcsv($line, escape: ''), array_filter(explode("\n", substr($files['entries.csv'], 3))));
    $entry = array_combine($rows[0], $rows[1]);
    expect(substr($files['entries.csv'], 0, 3))->toBe("\xEF\xBB\xBF")->and($rows)->toHaveCount(2)
        ->and($entry)->toMatchArray(['action_key' => 'rbac.role.updated', 'action' => __('audit_actions')['rbac.role.updated'], 'actor' => 'Sara Fixture', 'visibility' => 'high', 'reason' => "'=1+1", 'changes' => 'name: ማታ → Night'])
        ->and($entry['watermark'])->toContain('Hana Fixture')->toContain($id);
    foreach (['parameters.json', 'report.html', 'manifest.json'] as $name) {
        expect($files[$name])->toContain('Hana Fixture')->toContain($id);
    }
    expect($files['report.pdf'])->toStartWith('%PDF-')->and($files['report.html'])->toContain('ማታ')->toContain('<th scope="col">');

    $manifest = json_decode($files['manifest.json'], true);
    foreach ($manifest['files'] as $name => $file) {
        expect($file)->toBe(['sha256' => hash('sha256', $files[$name]), 'bytes' => strlen($files[$name])], $name);
    }
    expect(array_keys($manifest['files']))->toEqualCanonicalizing(['entries.csv', 'parameters.json', 'report.html', 'report.pdf'])
        ->and(json_decode($files['parameters.json'], true))->toMatchArray(['filters' => ['module' => 'rbac'], 'entries' => 1, 'complete' => true]);

    $trail = DB::table('audit_log')->where('entity', 'audit_export')->orderBy('id')->get();
    expect($trail->pluck('action_key')->all())->toBe(['audit.export_requested', 'audit.exported'])
        ->and(json_decode($trail[1]->payload, true))->toMatchArray(['entry_count' => 1, 'manifest_sha256' => hash('sha256', $files['manifest.json'])])
        ->and($trail->pluck('visibility')->unique()->all())->toBe(['high']);
});

it('AC-07/BR-02: an export of the exports is an entry too, and only the person who asked can download', function (): void {
    [$tenant, $officer] = auditReader(['audit.view', 'audit.export'], 'Hana Fixture');
    [, $other] = auditReader(['audit.view', 'audit.export'], 'Dawit Fixture', $tenant);
    $ask = ['source' => 'filters', 'formats' => ['csv'], 'filters' => ['module' => 'audit']];
    auditDoor($tenant, $officer, 'POST', 'audit/exports', $ask)->assertStatus(202);
    $second = auditDoor($tenant, $officer, 'POST', 'audit/exports', $ask)->json('id');
    expect(exportFiles($tenant, $second)['entries.csv'])->toContain('audit.exported')->toContain('audit.export_requested');

    auditDoor($tenant, $other, 'POST', "audit/exports/{$second}/download")->assertNotFound();
    expect(auditDoor($tenant, $officer, 'POST', "audit/exports/{$second}/download")->assertOk()->json('url'))->toContain($second)
        ->and(DB::table('audit_log')->where('action_key', 'audit.export_downloaded')->count())->toBe(1);
    $list = auditDoor($tenant, $other, 'GET', 'audit/exports/list')->json('items');
    expect($list)->toHaveCount(2)->and($list[0])->toMatchArray(['id' => $second, 'status' => 'ready', 'requested_by_label' => 'Hana Fixture']);
});

it('US-01: an investigation and the history of one object can be exported', function (): void {
    [$tenant, $officer] = auditReader(['audit.view', 'audit.export']);
    $role = auditEntry('rbac.role.created', entity: 'role')->entity_id;
    auditEntry('rbac.role.created', entity: 'role');
    $investigation = auditDoor($tenant, $officer, 'POST', 'audit/investigations', ['name' => 'All role changes', 'filters' => ['module' => 'rbac']])->json('id');

    $id = auditDoor($tenant, $officer, 'POST', 'audit/exports', ['source' => 'investigation', 'investigation' => $investigation, 'formats' => ['csv']])->json('id');
    expect(json_decode(exportFiles($tenant, $id)['parameters.json'], true))->toMatchArray(['investigation' => 'All role changes', 'entries' => 2]);
    $id = auditDoor($tenant, $officer, 'POST', 'audit/exports', ['source' => 'object', 'filters' => ['object_type' => 'role', 'object' => $role], 'formats' => ['csv']])->json('id');
    expect(json_decode(exportFiles($tenant, $id)['parameters.json'], true)['entries'])->toBe(1);
    foreach ([['source' => 'object', 'formats' => ['csv']], ['source' => 'investigation', 'formats' => ['csv']], ['source' => 'filters', 'formats' => ['xls']], ['source' => 'filters', 'formats' => []]] as $bad) {
        auditDoor($tenant, $officer, 'POST', 'audit/exports', $bad)->assertStatus(422);
    }
});

it('Doc 03 SEC-06: whoever lost the permission before the job ran gets no file', function (): void {
    [$tenant, $officer] = auditReader(['audit.view', 'audit.export']);
    Queue::fake();
    $id = auditDoor($tenant, $officer, 'POST', 'audit/exports', ['source' => 'filters', 'formats' => ['csv']])->json('id');
    DB::table('roles')->where('id', $officer->role_id)->update(['permissions' => json_encode(['audit.view'])]);
    app()->call([new RunAuditExport($tenant->identifier(), $id), 'handle']);
    expect(DB::table('audit_exports')->where('id', $id)->sole())->toMatchObject(['status' => 'failed', 'error_reference' => 'no_permission', 'storage_key' => null])
        ->and(Storage::disk(config()->string('media.disk'))->allFiles())->toBe([])
        ->and(DB::table('audit_log')->where('action_key', 'audit.exported')->count())->toBe(0);
});

it('FR-06: an export holds no entry its reader may not know of', function (): void {
    [$tenant, $officer] = auditReader(['audit.view', 'audit.export']);
    auditEntry('customer.rg_flag.set', entity: 'customer');
    auditEntry('customer.blocked', entity: 'customer');
    $id = auditDoor($tenant, $officer, 'POST', 'audit/exports', ['source' => 'filters', 'formats' => ['csv'], 'filters' => ['object_type' => 'customer']])->json('id');
    expect(exportFiles($tenant, $id)['entries.csv'])->toContain('customer.blocked')->not->toContain('rg_flag');
});

it('SS-01/FR-13: an export with the integrity report carries a signature that anybody can check, and a changed report fails it', function (): void {
    $tenant = auditCompany('2026-11-18');
    try {
        auditDays($tenant, ['2026-11-18' => 3, '2026-11-19' => 2]);
        advanceChain($tenant);
        [$id] = asTenant($tenant, function () use ($tenant): array {
            Queue::fake();
            activateTenant($tenant);
            [, $officer] = auditReader(['audit.view', 'audit.export'], 'Hana Fixture', $tenant);
            $id = auditDoor($tenant, $officer, 'POST', 'audit/exports', ['source' => 'verification', 'formats' => ['pdf'], 'filters' => ['from' => '2026-11-18', 'to' => '2026-11-19']])->json('id');
            commitFixtures();

            return [$id];
        });
        asPlatformWorker(static fn () => app()->call([new RunAuditExport($tenant->identifier(), $id), 'handle']));

        $files = exportFiles($tenant, $id);
        $signed = json_decode($files['verification.json'], true);
        expect(array_keys($files))->not->toContain('entries.csv')
            ->and($signed['report'])->toMatchArray(['status' => 'ok', 'entries_checked' => 5])->and(array_column($signed['report']['days'], 'day'))->toBe(['2026-11-18', '2026-11-19'])
            ->and(ReportSigner::isValid($signed))->toBeTrue()
            ->and($files['report.html'])->toContain('2026-11-18');
        $signed['report']['entries_checked'] = 6;
        expect(ReportSigner::isValid($signed))->toBeFalse();
    } finally {
        cleanupTenants([$tenant->identifier()]);
    }
});

it('FR-12/FR-06: an export that finds a broken day raises the alarm, says which days it did not check, and counts only the sensitive entries as read', function (): void {
    $tenant = auditCompany('2025-01-10');
    try {
        auditDays($tenant, ['2025-01-10' => 2, '2026-11-18' => 3]);
        auditDays($tenant, ['2026-11-19' => 1], 'rbac.role.updated', 'high');
        advanceChain($tenant);
        tamper($tenant, "UPDATE audit_log SET entity = 'nobody' WHERE occurred_at < '2025-02-01'");
        $export = static function (array $filters) use ($tenant): string {
            $id = asTenant($tenant, function () use ($tenant, $filters): string {
                Queue::fake();
                activateTenant($tenant);
                [, $officer] = auditReader(['audit.view', 'audit.export'], 'Hana '.Illuminate\Support\Str::random(5), $tenant);
                $id = auditDoor($tenant, $officer, 'POST', 'audit/exports', ['source' => 'filters', 'formats' => ['pdf'], 'filters' => $filters, 'with_verification' => true])->assertStatus(202)->json('id');
                commitFixtures();

                return $id;
            });
            asPlatformWorker(static fn () => app()->call([new RunAuditExport($tenant->identifier(), $id), 'handle']));

            return $id;
        };
        $files = exportFiles($tenant, $export(['from' => '2025-01-10', 'to' => '2026-11-19', 'actor_type' => 'system']));
        expect(json_decode($files['parameters.json'], true)['days_not_checked'])->toBe(['from' => '2025-01-10', 'before' => '2025-10-16'])->and($files['report.html'])->toContain('Not checked in this report')
            ->and(auditTable($tenant, 'audit_access_counts')->pluck('high_entries')->all())->toBe([1])
            ->and(auditTable($tenant, 'audit_log')->where('action_key', 'audit.verify.mismatch')->count())->toBe(0);
        $export(['from' => '2025-01-10', 'to' => '2025-01-11']);
        expect(auditTable($tenant, 'audit_log')->where('action_key', 'audit.verify.mismatch')->count())->toBe(1);
    } finally {
        cleanupTenants([$tenant->identifier()]);
    }
});

it('FS: a build that breaks tries again and ends with a reference, never with half a package; a second worker stays out', function (): void {
    [$tenant, $officer] = auditReader(['audit.view', 'audit.export']);
    Queue::fake();
    $id = auditDoor($tenant, $officer, 'POST', 'audit/exports', ['source' => 'filters', 'formats' => ['csv']])->json('id');
    $state = static fn (): object => DB::table('audit_exports')->where('id', $id)->sole();
    $job = new RunAuditExport($tenant->identifier(), $id);

    DB::table('audit_exports')->where('id', $id)->update(['status' => 'running', 'started_at' => DB::raw('now()')]);
    app()->call([$job, 'handle']);
    expect($state()->status)->toBe('running');                                    // another worker has it

    DB::table('audit_exports')->where('id', $id)->update(['status' => 'queued']);
    config(['media.disk' => 'no-such-disk']);
    expect(static fn () => app()->call([$job, 'handle']))->toThrow(InvalidArgumentException::class)->and($state()->status)->toBe('queued');
    $job->failed(new RuntimeException('fixture'));
    expect($state()->status)->toBe('failed')->and($state()->error_reference)->toStartWith('E-')->and($state()->storage_key)->toBeNull();
});

it('exports:tidy removes a package when its time is over and closes a build that died', function (): void {
    [$tenant, $officer] = auditReader(['audit.view', 'audit.export']);
    try {
        $ask = ['source' => 'filters', 'formats' => ['csv'], 'filters' => ['module' => 'rbac']];
        $old = auditDoor($tenant, $officer, 'POST', 'audit/exports', $ask)->json('id');
        $new = auditDoor($tenant, $officer, 'POST', 'audit/exports', $ask)->json('id');
        Queue::fake();
        $dead = auditDoor($tenant, $officer, 'POST', 'audit/exports', $ask)->json('id');
        DB::table('audit_exports')->where('id', $old)->update(['expires_at' => DB::raw("now() - interval '1 minute'")]);
        DB::table('audit_exports')->where('id', $dead)->update(['created_at' => DB::raw("now() - interval '1 hour'")]);
        commitFixtures();
        runScheduledCommand('exports:tidy');
        bindTenant($tenant);
        expect(DB::table('audit_exports')->orderBy('id')->pluck('status', 'id')->all())->toBe([$old => 'expired', $new => 'ready', $dead => 'failed']);
        Storage::disk(config()->string('media.disk'))->assertMissing(AuditExports::storageKey($tenant->identifier(), $old))->assertExists(AuditExports::storageKey($tenant->identifier(), $new));
        auditDoor($tenant, $officer, 'POST', "audit/exports/{$old}/download")->assertNotFound();
    } finally {
        cleanupTenants([$tenant->identifier()]);
    }
});
