<?php

declare(strict_types=1);

use App\Domain\Audit\Retention\AuditPartitions;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

require_once __DIR__.'/AuditSupport.php';

/*
| Doc 17 FR-11, SEC-01, BR-01, AC-02, T-01, FS-05: nobody in the application can change the log.
*/

const AUDIT_STORE = ['audit_log', 'audit_chain', 'audit_day_seals', 'audit_verifications'];

it('FR-11/SEC-01: no role of the application may UPDATE, DELETE or TRUNCATE the log, its chain, its seals or its checks', function (string $role): void {
    foreach (AUDIT_STORE as $table) {
        /** @var list<object{relname: string}> $all */
        $all = DB::connection('pgsql_migrator')->select('SELECT relname FROM pg_class c WHERE relname = ? OR EXISTS (SELECT 1 FROM pg_inherits i JOIN pg_class p ON p.oid = i.inhparent WHERE i.inhrelid = c.oid AND p.relname = ?)', [$table, $table]);
        foreach ($all as $relation) {
            foreach (['UPDATE', 'DELETE', 'TRUNCATE', 'TRIGGER'] as $right) {
                expect(DB::connection('pgsql_migrator')->scalar('SELECT has_table_privilege(?, ?, ?)', [$role, $relation->relname, $right]))->toBeFalse("{$role} holds {$right} on {$relation->relname}");
            }
        }
    }
})->with(['app', 'platform_admin']);

it('FR-11: the application can neither write a link nor a seal, nor choose the time of an entry', function (): void {
    bindTenant($tenant = createTenant());
    $entry = auditEntry();
    foreach ([
        ['INSERT INTO audit_chain (tenant_id, chain_day, position, audit_id, occurred_at, canon_version, entry_hash, chain_hash) VALUES (?, now(), 1, ?, now(), 1, \'x\', \'x\')', 'audit_chain'],
        ['INSERT INTO audit_day_seals (id, tenant_id, day, entry_count, final_hash, canon_version, seal_hash) VALUES (gen_random_uuid(), ?, now(), 0, ?, 1, \'x\')', 'audit_day_seals'],
        ["INSERT INTO audit_log (id, tenant_id, action_key, entity, actor_type, payload, occurred_at) VALUES (gen_random_uuid(), ?, 'x', ?, 'system', '{}', '2026-01-01')", 'audit_log'],
        ['DELETE FROM audit_chain_pending WHERE tenant_id = ? AND audit_id = ?', 'audit_chain_pending'],
    ] as [$sql, $table]) {
        expect(fn () => DB::transaction(fn () => DB::statement($sql, [$tenant->identifier(), $entry->id])))->toThrow(Illuminate\Database\QueryException::class, "permission denied for table {$table}");
    }
});

it('BR-01/AC-02: the only correction is a new entry that points to the wrong one', function (): void {
    bindTenant(createTenant());
    $wrong = auditEntry();
    $id = app(AuditLogger::class)->correct($wrong->id, 'The priority was urgent', ['new_priority' => 'urgent'], AuditActor::System);

    expect(DB::table('audit_log')->where('id', $id)->first(['action_key', 'corrects', 'entity_id', 'reason']))->toMatchObject(['action_key' => 'audit.corrected', 'corrects' => $wrong->id, 'entity_id' => $wrong->id, 'reason' => 'The priority was urgent'])
        ->and(DB::table('audit_log')->where('id', $wrong->id)->sole())->toEqual($wrong);
});

it('BR-06: a correction is as closed as the entry it is about', function (): void {
    bindTenant(createTenant());
    $audit = app(AuditLogger::class);
    $of = static fn (string $key, string $entity): string => (string) DB::table('audit_log')->where('id', $audit->correct(auditEntry($key, entity: $entity)->id, 'fixture', ['a' => 1], AuditActor::System))->value('visibility');
    expect($of('ticket.priority_changed', 'ticket'))->toBe('standard')->and($of('rbac.role.updated', 'role'))->toBe('high')
        ->and(fn () => $of('customer.rg_flag.set', 'customer'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $audit->correct((string) Str::uuid7(), 'fixture', [], AuditActor::System))->toThrow(InvalidArgumentException::class);
});

it('FR-07/FR-10: the entries from before this document get their class and their related objects, so that they are as closed and as held as new ones', function (): void {
    $tenant = createTenant();
    [$customer, $ticket] = [(string) Str::uuid7(), (string) Str::uuid7()];
    commitFixtures();
    try {
        $owner = DB::connection('pgsql_migrator');
        $ids = $owner->transaction(function () use ($owner, $tenant, $customer, $ticket): array {
            $owner->statement("SELECT set_config('app.tenant_id', ?, true)", [$tenant->identifier()]);
            $ids = [];
            // An action without details was stored as the list `[]`, and a list has no keys.
            foreach (['role' => ['rbac.role.updated', []], 'bare' => ['kb.review.resolved', []], 'moved' => ['ticket.priority_changed', ['customer_id' => $customer, 'ticket_id' => $ticket, 'text' => $customer]],
                'secret' => ['tenant.setting_changed', ['key' => 'auth.2fa.required']], 'plain' => ['tenant.setting_changed', ['key' => 'inbox.density']]] as $name => [$key, $payload]) {
                $owner->table('audit_log')->insert(['id' => $ids[$name] = (string) Str::uuid7(), 'tenant_id' => $tenant->identifier(), 'action_key' => $key, 'entity' => 'ticket', 'entity_id' => $ticket, 'actor_type' => 'system', 'payload' => json_encode($payload)]);
            }

            return $ids;
        });
        $migration = require database_path('migrations/2027_01_01_170100_audit_entry_model.php');
        DB::usingConnection('pgsql_migrator', static fn () => DB::transaction(static fn () => (new ReflectionMethod($migration, 'classify'))->invoke($migration, $tenant->identifier())));
        $rows = auditTable($tenant, 'audit_log')->whereIn('id', $ids)->get(['id', 'visibility', 'secondary_objects'])->keyBy('id');
        expect(array_map(static fn (string $id): string => $rows[$id]->visibility, $ids))->toBe(['role' => 'high', 'bare' => 'standard', 'moved' => 'standard', 'secret' => 'high', 'plain' => 'standard'])
            ->and(json_decode($rows[$ids['moved']]->secondary_objects, true))->toEqual([['id' => $customer, 'type' => 'customer']])
            ->and($rows[$ids['role']]->secondary_objects)->toBeNull();
    } finally {
        cleanupTenants([$tenant->identifier()]);
    }
});

it('AC-02: no route changes or deletes an entry', function (): void {
    foreach (Route::getRoutes() as $route) {
        $writes = array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS']) !== [];
        if ($writes && preg_match('#audit/(log|entries)#', $route->uri()) === 1) {
            test()->fail('A writing route on audit entries: '.implode('|', $route->methods()).' '.$route->uri());
        }
    }
    expect(true)->toBeTrue();
});

it('T-01/FS-05: six months of partitions are ready, for the log and for its chain, and the makers go on from there', function (): void {
    $partitions = app(AuditPartitions::class);
    $today = CarbonImmutable::now('UTC');
    expect($partitions->futureMonthsCovered($today))->toBe(AuditPartitions::MONTHS_AHEAD);

    $made = $partitions->ensureFutureMonths($today->startOfMonth()->addMonths(2));
    try {
        expect($made)->toHaveCount(4)->and($partitions->futureMonthsCovered($today->startOfMonth()->addMonths(2)))->toBe(6)
            ->and($partitions->ensureFutureMonths($today->startOfMonth()->addMonths(2)))->toBe([]);
        foreach ($made as $name) {
            expect(DB::connection('pgsql_migrator')->selectOne('SELECT relrowsecurity AS on, relforcerowsecurity AS forced FROM pg_class WHERE relname = ?', [$name]))->toMatchObject(['on' => true, 'forced' => true])
                ->and(DB::connection('pgsql_migrator')->scalar("SELECT has_table_privilege('app', ?, 'INSERT')", [$name]))->toBeFalse();
        }
    } finally {
        foreach ($made as $name) {
            DB::connection('pgsql_migrator')->statement("DROP TABLE {$name}");
        }
    }
});

it('T-01: every question of the viewer has an index that begins with the company', function (): void {
    /** @var list<object{def: string}> $indexes */
    $indexes = DB::connection('pgsql_migrator')->select("SELECT indexdef AS def FROM pg_indexes WHERE tablename = 'audit_log'");
    $all = implode("\n", array_column($indexes, 'def'));
    foreach (['(tenant_id, occurred_at DESC, id DESC)', '(tenant_id, actor_id, occurred_at DESC)', '(tenant_id, action_key, occurred_at DESC)', '(tenant_id, entity, entity_id, occurred_at DESC)', '(tenant_id, correlation_id)'] as $columns) {
        expect($all)->toContain($columns);
    }
});
