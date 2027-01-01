<?php

declare(strict_types=1);

use App\Domain\Audit\Chain\ReportSigner;
use App\Jobs\Audit\VerifyAuditDays;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__.'/AuditSupport.php';

/*
| Doc 17: what runs without anybody looking (checks, anchors, the summary of readers), and the
| doors of the integrity and holds pages.
*/

afterEach(function (): void {
    if (isset($this->tenant)) {
        cleanupTenants([$this->tenant->identifier()]);
    }
});

it('FR-13: audit:verify prints a signed report, --check accepts it and refuses a changed one, and a broken day fails with its place', function (): void {
    $this->tenant = auditCompany('2026-11-17');
    auditDays($this->tenant, ['2026-11-17' => 3, '2026-11-18' => 4]);
    advanceChain($this->tenant);
    $file = tempnam(sys_get_temp_dir(), 'test-');
    $run = fn (array $with): array => asPlatformWorker(static fn (): array => [Artisan::call('audit:verify', $with), Artisan::output()]);
    $range = ['tenant' => $this->tenant->identifier(), 'from' => '2026-11-17', 'to' => '2026-11-18'];

    [$code, $said] = $run($range + ['--out' => $file]);
    expect($code)->toBe(0)->and($said)->toContain('audit:verify: ok, 2 day(s), 7 entries');
    expect($run(['--check' => $file])[0])->toBe(0)->and($run(['--public-key' => true])[1])->toContain(ReportSigner::publicKey());
    file_put_contents($file, str_replace('"entries_checked": 7', '"entries_checked": 8', (string) file_get_contents($file)));
    expect($run(['--check' => $file])[0])->toBe(1);

    tamper($this->tenant, "UPDATE audit_log SET payload = payload || '{\"number\": 99}' WHERE occurred_at >= '2026-11-18' AND payload->>'number' = '2'");
    [$code, $said] = $run($range);
    expect($code)->toBe(1)->and($said)->toContain('MISMATCH on 2026-11-18')->toContain('docs/runbooks/audit-mismatch.md')
        ->and(base_path('docs/runbooks/audit-mismatch.md'))->toBeFile();
    expect($run(['tenant' => 'nobody', 'from' => 'yesterday'])[0])->toBe(2);
    unlink($file);
});

it('FR-12/R-04: the nightly sample always takes the newest sealed day and at least one in twenty, and a break wakes the owner', function (): void {
    $this->tenant = auditCompany('2026-10-20');
    auditDays($this->tenant, ['2026-10-20' => 1, '2026-11-19' => 2]);
    advanceChain($this->tenant);
    asPlatformWorker(static fn () => Artisan::call('audit:verify-sample'));
    $check = auditTable($this->tenant, 'audit_verifications')->where('trigger', 'nightly')->sole();
    expect($check->status)->toBe('ok')->and($check->day_to)->toBe('2026-11-19')->and($check->days_checked)->toBeGreaterThanOrEqual(2);

    tamper($this->tenant, "DELETE FROM audit_log WHERE occurred_at >= '2026-11-19' AND payload->>'number' = '1'");
    expect(asPlatformWorker(static fn (): int => Artisan::call('audit:verify-sample')))->toBe(1);
    $broken = auditTable($this->tenant, 'audit_verifications')->where('status', 'mismatch')->first();
    expect($broken->break_day)->toBe('2026-11-19')
        ->and(auditTable($this->tenant, 'audit_log')->where('action_key', 'audit.verify.mismatch')->exists())->toBeTrue();
});

it('FR-13: when several days are broken, each one says so, has its own alarm, and is good again only after a good check of that day', function (): void {
    $this->tenant = auditCompany('2026-11-15');
    auditDays($this->tenant, ['2026-11-15' => 2, '2026-11-16' => 2, '2026-11-17' => 2]);
    advanceChain($this->tenant);
    tamper($this->tenant, "UPDATE audit_log SET entity = 'nobody' WHERE occurred_at < '2026-11-16' OR occurred_at >= '2026-11-17' AND occurred_at < '2026-11-18'");
    $run = fn (string $from, string $to): int => asPlatformWorker(fn (): int => Artisan::call('audit:verify', ['tenant' => $this->tenant->identifier(), 'from' => $from, 'to' => $to]));
    $states = fn (): array => asTenant($this->tenant, static fn (): array => array_column(app(App\Domain\Audit\Reading\SealStates::class)->of(['2026-11-15', '2026-11-16', '2026-11-17']), 'state'));
    expect($run('2026-11-15', '2026-11-17'))->toBe(1)->and($states())->toBe(['mismatch', 'sealed', 'mismatch'])
        ->and(auditTable($this->tenant, 'audit_log')->where('action_key', 'audit.verify.mismatch')->pluck('payload')->map(static fn (string $p): string => json_decode($p, true)['day'])->sort()->values()->all())->toBe(['2026-11-15', '2026-11-17']);
    tamper($this->tenant, "UPDATE audit_log SET entity = 'ticket' WHERE occurred_at < '2026-11-16'");
    expect($run('2026-11-15', '2026-11-15'))->toBe(0)->and($states())->toBe(['sealed', 'sealed', 'mismatch'])
        ->and(fn () => app(App\Support\Operations\AuditChecks::class)->all()[0]->run())->not->toBeNull();
});

it('FR-12: an entry that somebody removes before it is linked breaks its day, with an alarm at once', function (): void {
    $this->tenant = auditCompany('2026-11-18');
    auditDays($this->tenant, ['2026-11-18' => 3]);
    tamper($this->tenant, "DELETE FROM audit_log WHERE payload->>'number' = '1'");
    Log::spy();
    advanceChain($this->tenant);
    Log::shouldHaveReceived('critical')->withArgs(static fn (string $message, array $context): bool => $message === 'AUDIT CHAIN MISMATCH' && $context['day'] === '2026-11-18')->once();
    expect(auditTable($this->tenant, 'audit_log')->where('action_key', 'audit.verify.mismatch')->count())->toBe(1);
    $day = verifyChain($this->tenant, '2026-11-18')['days'][0];
    expect($day['status'])->toBe('mismatch')->and($day['break'])->toMatchArray(['kind' => 'entry_missing', 'position' => 2]);
});

it('T-04/FS-04: a seal goes to the outside anchor with hashes only; one that is away waits, is tried later, and stops nothing', function (): void {
    config(['audit.anchor.driver' => 'http', 'audit.anchor.http.endpoint' => 'https://anchor.example/seals', 'audit.anchor.http.token' => 'fixture-token']);
    $this->tenant = auditCompany('2026-11-18');
    auditDays($this->tenant, ['2026-11-18' => 2]);
    Http::fakeSequence('anchor.example/*')->pushStatus(503)->push(['reference' => 'receipt-1'])->push(['reference' => 'receipt-2']);
    advanceChain($this->tenant);
    $anchors = fn () => auditTable($this->tenant, 'audit_anchors')->orderBy('day');
    expect($anchors()->pluck('status', 'day')->all())->toBe(['2026-11-18' => 'waiting', '2026-11-19' => 'waiting']);
    $run = static fn (): string => asPlatformWorker(static function (): string {
        Artisan::call('audit:anchor');

        return Artisan::output();
    });

    expect($run())->toContain('1 anchored, 1 still waiting');
    $away = $anchors()->first();
    expect($away)->status->toBe('waiting')->attempts->toBe(1)->and($away->last_error)->toBe(RuntimeException::class)
        ->and($anchors()->where('next_attempt_at', '>', DB::raw('now()'))->count())->toBe(1);
    // Not again before its time.
    expect($run())->toContain('0 anchored, 0 still waiting');
    DB::connection('pgsql_platform')->table('audit_anchors')->where('id', $away->id)->update(['next_attempt_at' => DB::raw('now()')]);
    $run();
    expect($anchors()->pluck('reference')->all())->toEqualCanonicalizing(['receipt-1', 'receipt-2']);

    Http::assertSent(function (Request $request): bool {
        $hash = auditTable($this->tenant, 'audit_day_seals')->where('day', $request['day'])->value('seal_hash');

        return array_keys($request->data()) === ['tenant', 'day', 'seal_hash'] && $request['seal_hash'] === $hash && $request->hasHeader('Authorization', 'Bearer fixture-token')
            && $request->hasHeader('Idempotency-Key', $this->tenant->identifier().'-'.$request['day']);
    });
    expect(verifyChain($this->tenant, '2026-11-18', '2026-11-19')['status'])->toBe('ok');
});

it('T-04: without an anchor nothing waits, and no address without https is written to', function (): void {
    $this->tenant = auditCompany('2026-11-19');
    auditDays($this->tenant, ['2026-11-19' => 1]);
    advanceChain($this->tenant);
    expect(auditTable($this->tenant, 'audit_anchors')->count())->toBe(0);

    config(['audit.anchor.http.endpoint' => 'http://anchor.example/seals']);
    Http::fake();
    expect(static fn () => app(App\Domain\Audit\Anchors\HttpAnchor::class)->write(['tenant' => 'x', 'day' => '2026-11-19', 'seal_hash' => 'y']))->toThrow(RuntimeException::class);
    Http::assertNothingSent();
});

it('SEC-05: the Object Lock anchor writes under a lock nobody can lift, to a key per company and day', function (): void {
    $sent = [];
    $wire = static function (Psr\Http\Message\RequestInterface $request) use (&$sent) {
        $sent[] = $request;

        return GuzzleHttp\Promise\Create::promiseFor(new GuzzleHttp\Psr7\Response(200, ['ETag' => '"x"']));
    };
    config(['audit.anchor.s3' => ['bucket' => 'fixture-seals', 'region' => 'eu-central-1', 'endpoint' => 'https://objects.example', 'key' => 'k', 'secret' => 's', 'lock_years' => 7]]);

    $where = app(App\Domain\Audit\Anchors\S3ObjectLockAnchor::class, ['client' => new GuzzleHttp\Client(['handler' => $wire])])->write(['tenant' => 'company', 'day' => '2026-11-19', 'seal_hash' => 'abc']);
    expect($where)->toBe('fixture-seals/audit-seals/company/2026-11-19.json')->and($sent)->toHaveCount(1)
        ->and($sent[0]->getMethod())->toBe('PUT')->and((string) $sent[0]->getUri())->toBe('https://objects.example/fixture-seals/audit-seals/company/2026-11-19.json')
        ->and($sent[0]->getHeaderLine('x-amz-object-lock-mode'))->toBe('COMPLIANCE')->and($sent[0]->getHeaderLine('x-amz-object-lock-retain-until-date'))->toStartWith('2033-11-19');
});

it('FR-06/SEC-02: the day after, each reader of sensitive entries is one entry, once', function (): void {
    [$this->tenant, $reader] = auditReader(['audit.view']);
    auditEntry('rbac.role.created', [], $reader, null, 'role');
    auditDoor($this->tenant, $reader, 'GET', 'audit/entries')->assertOk();
    DB::table('audit_access_counts')->update(['day' => DB::raw('day - 1')]);
    commitFixtures();
    runScheduledCommand('audit:access-summary');
    runScheduledCommand('audit:access-summary');
    bindTenant($this->tenant);
    $entry = DB::table('audit_log')->where('action_key', 'audit.access_summary')->sole();
    expect($entry->entity_id)->toBe($reader->identifier())->and($entry->visibility)->toBe('high')
        ->and(json_decode($entry->payload, true)['high_entries'])->toBeGreaterThan(0);
});

it('section 8: the integrity page lists days, checks and what waits for the anchor; a check on demand is an entry with a name', function (): void {
    [$this->tenant, $reader] = auditReader(['audit.view'], 'Hana Fixture');
    commitFixtures();
    DB::connection('pgsql_platform')->table('tenants')->where('id', $this->tenant->identifier())->update(['created_at' => '2026-11-18 08:00:00+00']);
    auditDays($this->tenant, ['2026-11-18' => 2, '2026-11-19' => 1]);
    advanceChain($this->tenant);
    bindTenant($this->tenant);

    $page = auditDoor($this->tenant, $reader, 'GET', 'audit/days?before=2026-11-21')->assertOk()->json();
    expect(array_column($page['days'], 'state', 'day'))->toMatchArray(['2026-11-19' => 'sealed', '2026-11-18' => 'sealed'])->and($page['anchor'])->toMatchArray(['driver' => null, 'waiting' => 0]);

    Queue::fake([VerifyAuditDays::class]);
    auditDoor($this->tenant, $reader, 'POST', 'audit/days/verify', ['from' => '2026-11-18', 'to' => '2026-11-19'])->assertStatus(202);
    $job = Queue::pushed(VerifyAuditDays::class)->sole();
    commitFixtures();
    asPlatformWorker(static fn () => app()->call([$job, 'handle']));
    bindTenant($this->tenant);
    $check = auditDoor($this->tenant, $reader, 'GET', 'audit/days')->json('checks.0');
    expect($check)->toMatchArray(['status' => 'ok', 'trigger' => 'command', 'day_from' => '2026-11-18', 'day_to' => '2026-11-19', 'entries_checked' => 3]);
    expect(DB::table('audit_log')->where('action_key', 'audit.verified')->where('actor_id', $reader->identifier())->value('actor_label'))->toBe('Hana Fixture');
    foreach ([['from' => '2026-11-19', 'to' => '2026-11-18'], ['from' => '2024-01-01', 'to' => '2026-11-18'], ['from' => '2026-11-18', 'to' => '2999-01-01'], []] as $wrong) {
        auditDoor($this->tenant, $reader, 'POST', 'audit/days/verify', $wrong)->assertStatus(422);
    }
});

it('FR-10: holds are read with audit.view, made and released with audit.export, and never without a reason', function (): void {
    [$this->tenant, $keeper] = auditReader(['audit.view', 'audit.export'], 'Hana Fixture');
    $reader = auditReader(['audit.view'], 'Reader Fixture', $this->tenant)[1];
    auditEntry(by: $keeper);
    $scope = ['scope' => 'actor', 'actor_id' => $keeper->identifier()];

    auditDoor($this->tenant, $reader, 'POST', 'audit/holds', $scope + ['reason' => 'not allowed'])->assertStatus(403);
    foreach ([$scope, $scope + ['reason' => 'x'], ['scope' => 'range', 'reason' => 'no days'], ['scope' => 'actor', 'reason' => 'nobody'], ['scope' => 'actor', 'actor_id' => (string) Str::uuid7(), 'reason' => 'a stranger']] as $wrong) {
        auditDoor($this->tenant, $keeper, 'POST', 'audit/holds', $wrong)->assertStatus(422);
    }
    expect(auditDoor($this->tenant, $keeper, 'GET', 'audit/holds/preview?'.http_build_query($scope))->json('count'))->toBeGreaterThan(0);
    $id = auditDoor($this->tenant, $keeper, 'POST', 'audit/holds', $scope + ['reason' => 'a dispute'])->assertStatus(201)->json('id');
    expect(auditDoor($this->tenant, $reader, 'GET', 'audit/holds/list')->assertOk()->json('items.0'))->toMatchArray(['id' => $id, 'actor_label' => 'Hana Fixture', 'created_by_label' => 'Hana Fixture', 'reason' => 'a dispute']);
    auditDoor($this->tenant, $reader, 'POST', "audit/holds/{$id}/release", ['reason' => 'not allowed'])->assertStatus(403);
    auditDoor($this->tenant, $keeper, 'POST', "audit/holds/{$id}/release", ['reason' => 'settled'])->assertOk();
    expect(auditDoor($this->tenant, $reader, 'GET', 'audit/holds/list?state=released')->json('items.0.release_reason'))->toBe('settled');
});
