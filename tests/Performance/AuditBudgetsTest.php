<?php

declare(strict_types=1);

use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../Feature/Audit/AuditSupport.php';

/*
| Doc 17 NFR-01 to NFR-03, on this machine: 100,000 entries, not the 100 million of the document.
| What carries over is the plan: every question reads through an index and never the whole table.
*/

it('NFR-01/NFR-02/NFR-03: writing, reading and linking stay inside their budgets with 100,000 entries', function (): void {
    [$tenant, $reader] = auditReader(['audit.view']);
    commitFixtures();
    try {
        DB::connection('pgsql_platform')->table('tenants')->where('id', $tenant->identifier())->update(['created_at' => '2026-10-01 00:00:00+00']);
        $owner = DB::connection('pgsql_migrator');
        $owner->transaction(static function () use ($owner, $tenant): void {
            $owner->statement("SELECT set_config('app.tenant_id', ?, true)", [$tenant->identifier()]);
            $owner->insert("
                INSERT INTO audit_log (id, tenant_id, action_key, module, visibility, entity, entity_id, actor_type, payload, occurred_at, correlation_id)
                SELECT gen_random_uuid(), ?, CASE WHEN n % 50 = 0 THEN 'customer.blocked' ELSE 'ticket.assigned' END, CASE WHEN n % 50 = 0 THEN 'customer' ELSE 'ticket' END, 'standard',
                       CASE WHEN n % 50 = 0 THEN 'customer' ELSE 'ticket' END, md5((n % 5000)::text)::uuid, 'system', jsonb_build_object('n', n), '2026-10-01 00:00:00+00'::timestamptz + n * interval '40 seconds', md5((n / 3)::text)::uuid
                FROM generate_series(1, 100000) n", [$tenant->identifier()]);
        });
        DB::connection('pgsql_migrator')->statement('ANALYZE audit_log');
        bindTenant($tenant);

        // The disk may still be writing down the 100,000 entries made above, and a write then waits for it. Such a wait falls into
        // one of five rounds; a slow write is slow in all of them. So the round in the middle speaks.
        $rounds = array_map(static fn (): array => measure(static fn () => app(AuditLogger::class)->record('ticket.priority_changed', 'ticket', (string) Str::uuid7(), AuditActor::System, ['ticket_id' => (string) Str::uuid7(), 'old_priority' => 'low', 'new_priority' => 'high']), 400), range(1, 5));
        usort($rounds, static fn (array $a, array $b): int => $a['p99'] <=> $b['p99']);
        $write = $rounds[2];
        reportBudget('audit write (NFR-01, inside the action)', assertedBudget(5.0), $write);
        assertBudget('audit write (NFR-01)', $write, 5.0);

        $object = md5('7');
        $object = substr($object, 0, 8).'-'.substr($object, 8, 4).'-'.substr($object, 12, 4).'-'.substr($object, 16, 4).'-'.substr($object, 20);
        foreach ([
            'newest page' => '', 'one action' => 'actions[]=customer.blocked', 'one object' => "object_type=ticket&object={$object}", 'one module and period' => 'module=customer&from=2026-10-10&to=2026-10-20',
        ] as $name => $query) {
            $read = measure(static fn () => auditDoor($tenant, $reader, 'GET', 'audit/entries?'.$query)->assertOk(), 20);
            reportBudget("viewer: {$name} (NFR-02)", assertedBudget(1000.0), $read);
            assertBudget("viewer: {$name} (NFR-02)", $read, 1000.0);
        }

        $start = microtime(true);
        $done = asPlatformWorker(static fn (): array => app(App\Domain\Audit\Chain\AuditChain::class)->advance($tenant->identifier(), CarbonImmutable::parse('2026-12-01', 'UTC')));
        $seconds = microtime(true) - $start;
        fwrite(STDERR, sprintf("\n  [audit] 100,000 entries linked and %d days sealed in %.1f s (%d a second)\n", $done['sealed'], $seconds, intdiv($done['linked'], max(1, (int) $seconds))));
        // A million entries a day are 12 a second (NFR-03).
        expect($done['linked'])->toBeGreaterThanOrEqual(100_000)->and($done['linked'] / $seconds)->toBeGreaterThan(200);
    } finally {
        cleanupTenants([$tenant->identifier()]);
    }
});
