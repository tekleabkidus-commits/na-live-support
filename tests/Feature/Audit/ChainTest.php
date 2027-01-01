<?php

declare(strict_types=1);

use App\Domain\Audit\Chain\AuditChain;
use App\Domain\Audit\Chain\Canonicalizer;
use App\Jobs\Audit\AdvanceAuditChain;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/AuditSupport.php';

/*
| Doc 17 FR-12, NFR-05, T-03, T-04, EC-01, EC-02, EC-07, FS-01, FS-02, AC-03: the hash chain, the
| daily seals, and what a check finds when somebody changed something.
*/

it('AC-03/FR-12: links every entry in order, seals each closed day, and the check says ok', function (): void {
    $tenant = auditCompany('2026-11-17');
    try {
        auditDays($tenant, ['2026-11-17' => 3, '2026-11-19' => 5, AUDIT_TODAY => 2]);
        $done = advanceChain($tenant);
        expect($done)->toBe(['linked' => 10, 'sealed' => 3, 'busy' => false]);

        $seals = auditTable($tenant, 'audit_day_seals')->orderBy('day')->get();
        // EC-02: the day without entries has a seal too.
        expect($seals->pluck('entry_count', 'day')->all())->toBe(['2026-11-17' => 3, '2026-11-18' => 0, '2026-11-19' => 5])
            ->and($seals[1]->prev_seal_hash)->toBe($seals[0]->seal_hash)->and($seals[2]->prev_seal_hash)->toBe($seals[1]->seal_hash);

        $report = verifyChain($tenant, '2026-11-17', '2026-11-19');
        expect($report['status'])->toBe('ok')->and($report['entries_checked'])->toBe(8);
        // FS-02: today is not sealed, and nobody says it is.
        expect(verifyChain($tenant, AUDIT_TODAY)['days'][0]['status'])->toBe('pending');
    } finally {
        cleanupTenants([$tenant->identifier()]);
    }
});

it('AC-03/FR-12: a change by somebody with full power over the database is found at its exact place', function (string $what, Closure $attack, string $kind, ?int $position): void {
    $tenant = auditCompany('2026-11-18');
    try {
        auditDays($tenant, ['2026-11-18' => 6, '2026-11-19' => 4]);
        advanceChain($tenant);
        $link = auditTable($tenant, 'audit_chain')->where('chain_day', '2026-11-18')->where('position', 4)->first();
        expect($attack($tenant, $link))->toBeGreaterThan(0);

        $report = verifyChain($tenant, '2026-11-18', '2026-11-19');
        expect($report['status'])->toBe('mismatch')
            ->and($report['days'][0]['break']['kind'])->toBe($kind)->and($report['days'][0]['break']['position'])->toBe($position)
            // The untouched day is still good, except where the day before it was sealed again.
            ->and($report['days'][1]['status'])->toBe($what === 'the seal' ? 'mismatch' : 'ok');
        expect(auditTable($tenant, 'audit_verifications')->where('status', 'mismatch')->value('break_position'))->toBe($position);
    } finally {
        cleanupTenants([$tenant->identifier()]);
    }
})->with([
    'an entry changed' => ['entry', fn ($t, $l) => tamper($t, "UPDATE audit_log SET payload = '{}' WHERE id = ?", [$l->audit_id]), 'entry_changed', 4],
    'its actor changed' => ['entry', fn ($t, $l) => tamper($t, "UPDATE audit_log SET actor_type = 'staff' WHERE id = ?", [$l->audit_id]), 'entry_changed', 4],
    'an entry deleted' => ['entry', fn ($t, $l) => tamper($t, 'DELETE FROM audit_log WHERE id = ?', [$l->audit_id]), 'entry_missing', 4],
    'entry and link deleted' => ['link', function ($t, $l) {
        tamper($t, 'DELETE FROM audit_log WHERE id = ?', [$l->audit_id]);

        return tamper($t, 'DELETE FROM audit_chain WHERE audit_id = ?', [$l->audit_id]);
    }, 'link_missing', 4],
    'the last link deleted' => ['link', fn ($t, $l) => tamper($t, "DELETE FROM audit_chain WHERE chain_day = '2026-11-18' AND position = 6"), 'entry_without_link', null],
    'a link changed' => ['link', fn ($t, $l) => tamper($t, "UPDATE audit_chain SET chain_hash = repeat('0', 64) WHERE audit_id = ?", [$l->audit_id]), 'link_changed', 4],
    'an entry slipped in' => ['entry', function ($t) {
        auditDays($t, ['2026-11-18' => 1]);

        return tamper($t, 'DELETE FROM audit_chain_pending');
    }, 'entry_without_link', null],
    'the seal changed' => ['the seal', fn ($t, $l) => tamper($t, "UPDATE audit_day_seals SET seal_hash = repeat('0', 64) WHERE day = '2026-11-18'"), 'seal_changed', null],
    'the count in the seal changed' => ['entry', fn ($t, $l) => tamper($t, "UPDATE audit_day_seals SET entry_count = 5 WHERE day = '2026-11-18'"), 'seal_changed', null],
]);

it('NFR-05/FS-01: a writer that is killed in the middle leaves no gap and no double', function (): void {
    $tenant = auditCompany('2026-11-19');
    config(['audit.chain.batch' => 40]);
    try {
        auditDays($tenant, ['2026-11-19' => 200]);
        // The process ends after the links are written and before the batch is committed, twice.
        $kills = 2;
        DB::connection('pgsql_platform')->beforeExecuting(function (string $sql) use (&$kills): void {
            if ($kills > 0 && str_contains($sql, 'delete from "audit_chain_pending"')) {
                $kills--;
                throw new RuntimeException('killed');
            }
        });
        for ($i = 0; $i < 2; $i++) {
            expect(fn () => advanceChain($tenant))->toThrow(RuntimeException::class, 'killed');
        }
        expect(auditTable($tenant, 'audit_chain')->count())->toBe(0)->and(auditTable($tenant, 'audit_chain_pending')->count())->toBe(200);

        advanceChain($tenant);
        expect(auditTable($tenant, 'audit_chain')->count())->toBe(200)
            ->and(auditTable($tenant, 'audit_chain')->distinct()->count('audit_id'))->toBe(200)
            ->and(auditTable($tenant, 'audit_chain_pending')->count())->toBe(0)
            ->and(auditTable($tenant, 'audit_chain')->max('position'))->toBe(200)
            ->and(verifyChain($tenant, '2026-11-19')['status'])->toBe('ok');
    } finally {
        cleanupTenants([$tenant->identifier()]);
    }
});

it('T-03: two writers of the same company: the second one steps back, and another company does not wait', function (): void {
    [$one, $two] = [auditCompany('2026-11-19'), auditCompany('2026-11-19')];
    $holder = DB::connectUsing('chain_holder', config('database.connections.pgsql_platform'), force: true);
    try {
        auditDays($one, ['2026-11-19' => 2]);
        auditDays($two, ['2026-11-19' => 2]);
        $holder->beginTransaction();
        $holder->select('SELECT pg_advisory_xact_lock(?, hashtext(?))', [0x61756463, $one->identifier()]);

        expect(advanceChain($one)['busy'])->toBeTrue()->and(advanceChain($two)['linked'])->toBe(2);
        $holder->rollBack();
        expect(advanceChain($one)['linked'])->toBe(2);
    } finally {
        $holder->transactionLevel() > 0 && $holder->rollBack();
        DB::purge('chain_holder');
        cleanupTenants([$one->identifier(), $two->identifier()]);
    }
});

it('EC-01: an entry that is committed after its day was sealed is linked into the first open day', function (): void {
    $tenant = auditCompany('2026-11-18');
    try {
        auditDays($tenant, ['2026-11-18' => 2]);
        advanceChain($tenant, '2026-11-19');
        auditDays($tenant, ['2026-11-18' => 1, '2026-11-19' => 1]);
        advanceChain($tenant);

        expect(auditTable($tenant, 'audit_chain')->orderBy('chain_day')->orderBy('position')->pluck('chain_day')->all())->toBe(['2026-11-18', '2026-11-18', '2026-11-19', '2026-11-19'])
            ->and(verifyChain($tenant, '2026-11-18', '2026-11-19')['status'])->toBe('ok');
    } finally {
        cleanupTenants([$tenant->identifier()]);
    }
});

it('FS-02: a day with an entry that still waits is not sealed', function (): void {
    $tenant = auditCompany('2026-11-18');
    try {
        auditDays($tenant, ['2026-11-18' => 1]);
        advanceChain($tenant, '2026-11-19');
        auditDays($tenant, ['2026-11-19' => 1]);
        // The writer cannot link: a batch of zero stands for a writer that is down.
        config(['audit.chain.batch' => 0]);
        expect(advanceChain($tenant)['sealed'])->toBe(0)->and(verifyChain($tenant, '2026-11-19')['days'][0]['status'])->toBe('pending');
        config(['audit.chain.batch' => 500]);
        expect(advanceChain($tenant)['sealed'])->toBe(1);
    } finally {
        cleanupTenants([$tenant->identifier()]);
    }
});

it('EC-07: during a change of the canonical form both forms are written, checked and named in the seal; a day keeps the forms it began with', function (): void {
    $tenant = auditCompany('2026-11-17');
    try {
        auditDays($tenant, ['2026-11-17' => 2]);
        advanceChain($tenant, '2026-11-17');            // the day begins in form 1 alone
        config(['audit.chain.next' => 2]);
        auditDays($tenant, ['2026-11-17' => 1, '2026-11-18' => 2]);
        advanceChain($tenant, '2026-11-19');
        config(['audit.chain.version' => 2, 'audit.chain.next' => null]);
        auditDays($tenant, ['2026-11-19' => 2]);
        advanceChain($tenant);

        $seals = auditTable($tenant, 'audit_day_seals')->orderBy('day')->get()->map(fn ($s) => [$s->canon_version, $s->next_version, $s->next_final_hash !== null])->all();
        expect($seals)->toBe([[1, null, false], [1, 2, true], [2, null, false]])
            ->and(verifyChain($tenant, '2026-11-17', '2026-11-19')['status'])->toBe('ok');

        // The second form is really checked, not only stored.
        tamper($tenant, "UPDATE audit_chain SET next_entry_hash = repeat('0', 64) WHERE chain_day = '2026-11-18' AND position = 1");
        expect(verifyChain($tenant, '2026-11-18')['days'][0]['break'])->toMatchArray(['position' => 1, 'kind' => 'entry_changed']);
    } finally {
        cleanupTenants([$tenant->identifier()]);
    }
});

it('T-04: the canonical form is stable: key order and spacing of the stored JSON do not matter, a value does', function (): void {
    $row = fn (string $payload) => (object) ['id' => 'x', 'payload' => $payload, 'schema_violation' => false];
    foreach ([1, 2] as $version) {
        expect(Canonicalizer::entryHash($row('{"b": {"d":1,"c":[2,1]}, "a": 1.0}'), $version))->toBe(Canonicalizer::entryHash($row('{"a":1.0,"b":{"c":[2,1],"d":1}}'), $version))
            ->and(Canonicalizer::entryHash($row('{"a":[1,2]}'), $version))->not->toBe(Canonicalizer::entryHash($row('{"a":[2,1]}'), $version));
    }
    // Pinned: a change here changes the meaning of every stored hash. Add a new version instead.
    expect(Canonicalizer::text($row('{"b":"ሰላም/x","a":1}'), 1))->toBe('{"id":"x","tenant_id":null,"occurred":null,"action_key":null,"module":null,"visibility":null,"entity":null,"entity_id":null,"object_label":null,"secondary_objects":null,"actor_type":null,"actor_id":null,"actor_label":null,"on_behalf_of_type":null,"on_behalf_of_id":null,"on_behalf_of_label":null,"payload":{"a":1,"b":"ሰላም/x"},"old":null,"new":null,"reason":null,"ip":null,"user_agent":null,"correlation_id":null,"corrects":null,"schema_violation":false}')
        ->and(Canonicalizer::text($row('{"a":1}'), 2))->toBe("v2\n".'{"id":"x","payload":{"a":1},"schema_violation":false}');
});

it('T-04: the example in docs/AUDIT-CANONICAL-FORM.md is what this system computes', function (): void {
    $doc = (string) file_get_contents(base_path('docs/AUDIT-CANONICAL-FORM.md'));
    preg_match('/```\n(\{"id".+\})\n```/', $doc, $text);
    preg_match_all('/\| `([0-9a-f]{64})` \|/', $doc, $hashes);
    $entry = json_decode($text[1]);
    foreach (['payload'] as $json) {
        $entry->$json = json_encode($entry->$json, JSON_UNESCAPED_UNICODE);
    }
    $start = Canonicalizer::dayStart($entry->tenant_id, '2027-01-01', 1);
    $link = Canonicalizer::link($start, Canonicalizer::entryHash($entry, 1));
    expect(Canonicalizer::text($entry, 1))->toBe($text[1])->and([$start, Canonicalizer::entryHash($entry, 1), $link, AuditChain::sealHash([
        'tenant_id' => $entry->tenant_id, 'day' => '2027-01-01', 'entry_count' => 1, 'final_hash' => $link, 'canon_version' => 1, 'next_version' => null, 'next_final_hash' => null, 'prev_seal_hash' => null,
    ])])->toBe($hashes[1]);
});

it('D-4: entries from before the chain are linked by the first run, and their seals say "afterwards"', function (): void {
    $tenant = auditCompany('2026-11-10');
    try {
        auditDays($tenant, ['2026-11-10' => 2, '2026-11-19' => 1]);
        tamper($tenant, 'DELETE FROM audit_chain_pending');  // as they were before the trigger existed
        advanceChain($tenant);

        $seals = auditTable($tenant, 'audit_day_seals')->orderBy('day')->get();
        expect($seals)->toHaveCount(10)->and($seals->where('retroactive', true)->count())->toBe(9)->and($seals->last()->retroactive)->toBeFalse()
            ->and(verifyChain($tenant, '2026-11-10', '2026-11-19'))->toMatchArray(['status' => 'ok', 'entries_checked' => 3]);
        // The feed is for news: old entries are not told again.
        expect(auditTable($tenant, 'outbox')->where('name', 'audit.high_visibility_recorded')->count())->toBe(0);
    } finally {
        cleanupTenants([$tenant->identifier()]);
    }
});

it('D-4: a company that was made on the day of the upgrade, before it, is linked at once and not reported as changed', function (): void {
    $tenant = auditCompany(now('UTC')->toDateString());
    try {
        auditDays($tenant, [now('UTC')->toDateString() => 2]);
        tamper($tenant, 'DELETE FROM audit_chain_pending');
        expect(runScheduledCommand('audit:chain', ['--now' => true]))->toBe(0)
            ->and(auditTable($tenant, 'audit_chain')->count())->toBe(2)->and(auditTable($tenant, 'audit_chain_pending')->count())->toBe(0);
    } finally {
        cleanupTenants([$tenant->identifier()]);
    }
});

it('NFR-03: the schedule gives every company with open work its own job on the audit queue', function (): void {
    [$busy, $new] = [auditCompany(now('UTC')->subDays(3)->toDateString()), createTenant()];
    commitFixtures();
    try {
        Queue::fake();
        expect(runScheduledCommand('audit:chain'))->toBe(0);
        Queue::assertPushedOn('audit', AdvanceAuditChain::class, fn (AdvanceAuditChain $job): bool => $job->companyId === $busy->identifier());
        // A company that began today has no closed day and, here, no entry.
        Queue::assertNotPushed(AdvanceAuditChain::class, fn (AdvanceAuditChain $job): bool => $job->companyId === $new->identifier());

        expect(runScheduledCommand('audit:chain', ['--now' => true]))->toBe(0)
            ->and(auditTable($busy, 'audit_day_seals')->count())->toBe(3);
    } finally {
        cleanupTenants([$busy->identifier(), $new->identifier()]);
    }
});
