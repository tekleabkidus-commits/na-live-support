<?php

declare(strict_types=1);

use App\Jobs\Customers\CustomerExportJob;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require_once __DIR__.'/PrivacySupport.php';

/*
| Doc 17 FR-14, T-06, SEC-03, AC-06: everything a customer is entitled to, and nothing of the
| staff's own.
*/

beforeEach(function (): void {
    Storage::fake(config()->string('media.disk'));
    [$this->tenant, $this->asks, $this->other] = erasureCompany();
    $this->subject = subjectWithEverything($this->tenant, $this->asks);
});

afterEach(function (): void {
    cleanupTenants([$this->tenant->identifier()]);
});

/** @return array<string, string> */
function packageOf(Tenant $tenant, string $id): array
{
    $path = tempnam(sys_get_temp_dir(), 'test-');
    file_put_contents($path, (string) Storage::disk(config()->string('media.disk'))->get(CustomerExportJob::storageKey($tenant->identifier(), $id)));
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

function makePackage(Tenant $tenant, User $by, string $customer): string
{
    return auditDoor($tenant, $by, 'POST', 'privacy/exports', ['customer_id' => $customer])->assertStatus(202)->json('id');
}

it('FR-14/AC-06: every kind of data is in it, internal notes and failed answers are not, and staff are a role', function (): void {
    auditEntry('customer.updated', [], $this->asks, $this->subject['customer'], 'customer');
    $files = packageOf($this->tenant, makePackage($this->tenant, $this->asks, $this->subject['customer']));
    $of = static fn (string $file, string $list): array => json_decode($files[$file], true)[$list];

    $profile = array_column(array_reverse($of('profile.json', 'profile')), 'value', 'field'); // the profile asked for comes before the one merged into it
    expect($profile)->toMatchArray(['display_name' => 'Zerubabel Fixture', 'account_phone' => '+251900001717', 'account_telegram' => '7788990011', 'player_id' => 'Zerubabel-77', 'responsible_gaming_set' => 'Zerubabel asked for a break']);

    $messages = $of('messages.json', 'messages');
    expect(array_column($messages, 'from'))->toBe(['customer', 'customer', 'agent'])
        ->and($messages[0]['text'])->toBe('My name is Zerubabel, my number is +251900001717')->and($messages[1]['files'])->toBe(['file-0001.jpg'])
        ->and($of('files-manifest.json', 'files')[0])->toMatchArray(['name' => 'file-0001.jpg', 'bytes' => 1234, 'status' => 'available', 'conversation' => 1]);
    expect($of('tickets.json', 'tickets')[0]['subject'])->toBe('Deposit of Zerubabel')
        ->and($of('ratings.json', 'ratings')[0])->toMatchArray(['score' => 4, 'comment' => 'Thank you, Zerubabel'])
        ->and($of('sms.json', 'sms'))->toHaveCount(1)
        ->and(array_column($of('choices.json', 'choices'), 'choice'))->toEqualCanonicalizing(['sms_opt_out', 'no_marketing']);
    $history = $of('history.json', 'history');
    expect(array_unique(array_column($history, 'by')))->toBe(['agent'])->and(array_column($history, 'action'))->toContain(__('audit_actions')['customer.updated']);

    $all = implode("\n", array_diff_key($files, ['report.pdf' => 1]));
    expect($all)->not->toContain('Internal:')->not->toContain('Called Zerubabel back')->not->toContain('Never arrived')->not->toContain('Hana Fixture')
        ->not->toContain($this->subject['key'])->not->toContain('X-Amz')
        ->and($files['report.pdf'])->toStartWith('%PDF-')->and($files['report.html'])->toContain('<th scope="col">')->toContain('Thank you, Zerubabel');
    foreach (json_decode($files['manifest.json'], true)['files'] as $name => $sum) {
        expect($sum)->toBe(['sha256' => hash('sha256', $files[$name]), 'bytes' => strlen($files[$name])], $name);
    }
});

it('FR-14/BR-03: whoever may not see the responsible-gaming flag gets a package that does not mention it, and nothing tells them so', function (): void {
    $files = packageOf($this->tenant, makePackage($this->tenant, $this->other, $this->subject['customer']));
    $all = strtolower(implode("\n", array_diff_key($files, ['report.pdf' => 1])));
    expect($all)->not->toContain('responsible')->not->toContain('asked for a break')->not->toContain('rg_');
    $page = auditPage($this->tenant, $this->other, 'privacy/exports');
    expect(strtolower(json_encode($page['t']['exports'])))->not->toContain('responsible');
});

it('FR-14: the document is in the customer\'s language, not in the language of whoever asked', function (): void {
    DB::table('customers')->where('id', $this->subject['customer'])->update(['language' => 'am']);
    $files = packageOf($this->tenant, makePackage($this->tenant, $this->asks, $this->subject['customer']));
    expect($files['report.html'])->toContain('<html lang="am">')->toContain('የእርስዎ መረጃ');
});

it('T-06: links to the files are made when somebody asks for them, live for a quarter of an hour, only for the one who asked, and never for a blocked file', function (): void {
    DB::connection('pgsql_platform')->table('messages')->where('kind', 'photo')->update(['media' => json_encode([
        ['kind' => 'photo', 'mime' => 'image/jpeg', 'bytes' => 1234, 'storage_key' => $this->subject['key'], 'scan_status' => 'clean'], ['kind' => 'document', 'mime' => 'application/pdf', 'bytes' => 9, 'storage_key' => null, 'scan_status' => 'infected']])]);
    $id = makePackage($this->tenant, $this->asks, $this->subject['customer']);
    $files = auditDoor($this->tenant, $this->asks, 'GET', "privacy/exports/{$id}/files")->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json();
    expect($files['minutes'])->toBe(15)->and(array_column($files['items'], 'name'))->toBe(['file-0001.jpg', 'file-0002.pdf'])
        ->and($files['items'][0]['url'])->toContain('0.jpg')->and($files['items'][1]['url'])->toBeNull();
    foreach (["privacy/exports/{$id}/files", "privacy/exports/{$id}/download"] as $door) {
        auditDoor($this->tenant, $this->other, 'GET', $door)->assertStatus(404);
    }
});

it('FR-14/SEC-06: asking, making and fetching are entries; the list shows everybody\'s packages; after three days the file is gone', function (): void {
    $id = makePackage($this->tenant, $this->asks, $this->subject['customer']);
    auditDoor($this->tenant, $this->asks, 'GET', "privacy/exports/{$id}/download")->assertOk();
    expect(DB::table('audit_log')->whereIn('action_key', ['customer.export_requested', 'customer.exported', 'subject_export.generated', 'subject_export.downloaded'])->orderBy('id')->pluck('action_key')->all())
        ->toBe(['customer.export_requested', 'customer.exported', 'subject_export.generated', 'subject_export.downloaded']);
    $row = auditDoor($this->tenant, $this->other, 'GET', 'privacy/exports/list')->assertOk()->json('items.0');
    expect($row)->toMatchArray(['id' => $id, 'status' => 'ready', 'mine' => false, 'requested_by_label' => 'Hana Fixture', 'files' => 1])->and($row['counts'])->toMatchArray(['messages' => 3, 'tickets' => 1]);

    DB::table('subject_exports')->where('id', $id)->update(['expires_at' => DB::raw("now() - interval '1 minute'")]);
    auditDoor($this->tenant, $this->asks, 'GET', "privacy/exports/{$id}/download")->assertStatus(404);
    runScheduledCommand('exports:tidy');
    bindTenant($this->tenant);
    expect(DB::table('subject_exports')->where('id', $id)->value('status'))->toBe('expired')
        ->and(Storage::disk(config()->string('media.disk'))->exists(CustomerExportJob::storageKey($this->tenant->identifier(), $id)))->toBeFalse();
});

it('EC-10: a package that was waiting when the erasure was approved is not made, and one made earlier goes with the erasure', function (): void {
    $made = makePackage($this->tenant, $this->asks, $this->subject['customer']);
    $key = CustomerExportJob::storageKey($this->tenant->identifier(), $made);
    expect(Storage::disk(config()->string('media.disk'))->exists($key))->toBeTrue();

    $request = eraseNow($this->tenant, $this->asks, $this->other, $this->subject['customer']);
    expect($request->status)->toBe('completed')->and(Storage::disk(config()->string('media.disk'))->exists($key))->toBeFalse()
        ->and(DB::table('subject_exports')->where('id', $made)->value('status'))->toBe('expired')
        ->and(array_column(json_decode($request->report, true)['classes'], 'before', 'class')['packages'])->toBe(1);

    $late = (string) Str::uuid7();
    (new CustomerExportJob($this->tenant->identifier(), $late, $this->subject['customer'], $this->asks->identifier()))->handle();
    expect(DB::table('subject_exports')->where('id', $late)->value('error_reference'))->toBe('erased')
        ->and(Storage::disk(config()->string('media.disk'))->exists(CustomerExportJob::storageKey($this->tenant->identifier(), $late)))->toBeFalse();
});

it('EC-10: a package whose customer is being erased by the time it is built is thrown away, file and all', function (): void {
    [$tenant, $asks, $decides] = erasureCompany();
    try {
        $subject = subjectWithEverything($tenant, $asks);
        Queue::fake();
        $export = app(App\Domain\Privacy\SubjectExport\SubjectExports::class)->request($asks, $subject['customer']);
        $approved = false;
        DB::listen(function (Illuminate\Database\Events\QueryExecuted $query) use (&$approved, $asks, $decides, $subject): void {
            // While the last section is being written, somebody approves.
            if (! $approved && str_contains($query->sql, 'storage_key')) {
                $approved = true;
                $requests = app(App\Domain\Privacy\Erasure\ErasureRequests::class);
                $id = $requests->create($asks, $subject['customer'], ['source' => 'customer_request', 'scope' => 'full', 'notes' => 'asked in writing'])['id'];
                $requests->approve($decides, $id, null, reviewDigest($id));
            }
        });
        app()->call([new CustomerExportJob($tenant->identifier(), $export, $subject['customer'], $asks->identifier()), 'handle']);
        bindTenant($tenant);
        $row = DB::table('subject_exports')->where('id', $export)->sole();
        expect($approved)->toBeTrue()->and($row->status)->toBe('failed')->and($row->error_reference)->toBe('erased')->and($row->storage_key)->toBeNull()
            ->and(Storage::disk(config()->string('media.disk'))->exists(CustomerExportJob::storageKey($tenant->identifier(), $export)))->toBeFalse()
            ->and(DB::table('audit_log')->where('action_key', 'customer.exported')->count())->toBe(0);
    } finally {
        cleanupTenants([$tenant->identifier()]);
    }
});

it('FR-14: the words that staff write about a customer for each other are not in the package: notes, labels, the reason of a block', function (): void {
    [$tenant, $asks] = erasureCompany();
    try {
        $subject = subjectWithEverything($tenant, $asks);
        DB::table('customers')->where('id', $subject['customer'])->update(['blocked' => true, 'blocked_at' => now()]);
        $rows = iterator_to_array((new App\Domain\Customers\Privacy\CollectProfile)->rows(new App\Domain\Privacy\SubjectExport\Subject($subject['customer'], [$subject['customer']], false)), false);
        expect(json_encode($rows))->not->toContain('shouted')->not->toContain('-vip')->and(array_column($rows, 'value', 'field'))->toMatchArray(['blocked' => 'Yes', 'display_name' => 'Zerubabel Fixture']);
    } finally {
        cleanupTenants([$tenant->identifier()]);
    }
});
