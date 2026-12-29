<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

/**
 * N-01, one database rule for ALL tenant tables (Doc 01 NFR-01, AC-01's structural half).
 *
 * Read from pg_catalog, never from a list: every table and every partition that has a `tenant_id` column, and
 * `tenants` itself (its tenant column is `id`), must have
 * row-level security enabled AND forced, `tenant_id` NOT NULL, a policy for all commands that compares `tenant_id`
 * with the session's tenant when reading (USING) and when writing (WITH CHECK), and no other permissive policy —
 * Postgres joins permissive policies with OR, so a second one could only widen the first. A new table without this
 * turns the first test red. The scratch tables below show that each rule can fail.
 */
const TENANT_POLICY = "/^\(%s = \(current_setting\('app\.tenant_id'::text(, true)?\)\)::uuid\)$/";

/**
 * @return array<string, list<string>> table => what is wrong with it (an empty list = protected)
 */
function tenantTableProblems(string $schema = 'public'): array
{
    $migrator = DB::connection('pgsql_migrator');
    /** @var list<object{oid: int, name: string, tenant_column: string, enabled: bool, forced: bool, required: bool}> $tables */
    $tables = $migrator->select("
        SELECT c.oid, c.relname AS name, a.attname AS tenant_column, c.relrowsecurity AS enabled, c.relforcerowsecurity AS forced, a.attnotnull AS required
        FROM pg_class c
        JOIN pg_namespace n ON n.oid = c.relnamespace
        JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = CASE WHEN c.relname = 'tenants' THEN 'id' ELSE 'tenant_id' END AND NOT a.attisdropped
        WHERE n.nspname = ? AND c.relkind IN ('r', 'p')
        ORDER BY c.relname
    ", [$schema]);

    $problems = [];
    foreach ($tables as $table) {
        /** @var list<object{cmd: string, reads: string|null, writes: string|null}> $policies */
        $policies = $migrator->select('
            SELECT polcmd::text AS cmd, pg_get_expr(polqual, polrelid) AS reads, pg_get_expr(polwithcheck, polrelid) AS writes
            FROM pg_policy WHERE polrelid = ? AND polpermissive
        ', [$table->oid]);
        $rule = sprintf(TENANT_POLICY, $table->tenant_column);
        $isTenantPolicy = static fn (object $p): bool => $p->cmd === '*'
            && preg_match($rule, (string) $p->reads) === 1
            && preg_match($rule, (string) $p->writes) === 1;
        $good = count(array_filter($policies, $isTenantPolicy));

        $problems[$table->name] = array_keys(array_filter([
            'row-level security is off' => ! $table->enabled,
            'row-level security is not forced' => ! $table->forced,
            'tenant_id may be null' => ! $table->required,
            'no tenant policy for reading and writing' => $good === 0,
            'another permissive policy' => count($policies) > $good,
        ]));
    }

    return $problems;
}

it('protects every table and partition that has a tenant_id', function (): void {
    $problems = tenantTableProblems();
    // Not a product table: tests/Feature/Rbac/ScopeFixtureTest.php makes it, without row-level security on purpose.
    unset($problems['rbac_scope_fixture_items']);

    // A floor, so that a broken catalog query cannot pass empty; partitions are in the set.
    expect(count($problems))->toBeGreaterThanOrEqual(100)
        ->and($problems)->toHaveKeys(['tenants', 'tickets', 'messages', 'customers', 'audit_log', 'events'])
        ->and(preg_grep('/^events_\d{4}_\d{2}$/', array_keys($problems)))->not->toBeEmpty()
        ->and(array_filter($problems))->toBe([]);
});

it('names each kind of missing protection, on scratch tables', function (): void {
    $migrator = DB::connection('pgsql_migrator');
    $own = "tenant_id = current_setting('app.tenant_id')::uuid";
    $protect = static fn (string $t, string $using, string $check): array => [
        "ALTER TABLE {$t} ENABLE ROW LEVEL SECURITY",
        "ALTER TABLE {$t} FORCE ROW LEVEL SECURITY",
        "CREATE POLICY p ON {$t} USING ({$using}) WITH CHECK ({$check})",
    ];

    $migrator->beginTransaction(); // rolled back below: no scratch table outlives this test
    try {
        $migrator->statement('CREATE SCHEMA scratch_protection');
        foreach (['good', 'off', 'not_forced', 'no_policy', 'open_read', 'open_write', 'second', 'read_only', 'other_column'] as $name) {
            $migrator->statement("CREATE TABLE scratch_protection.{$name} (tenant_id uuid NOT NULL)");
        }
        $migrator->statement('CREATE TABLE scratch_protection.nullable (tenant_id uuid)');
        $migrator->statement('CREATE TABLE scratch_protection.parent (tenant_id uuid NOT NULL, at date NOT NULL) PARTITION BY RANGE (at)');
        $migrator->statement("CREATE TABLE scratch_protection.bare_partition PARTITION OF scratch_protection.parent FOR VALUES FROM ('2026-01-01') TO ('2026-02-01')");

        foreach (['good', 'off', 'not_forced', 'second', 'nullable', 'parent'] as $name) {
            foreach ($protect("scratch_protection.{$name}", $own, $own) as $sql) {
                $migrator->statement($sql);
            }
        }
        $migrator->statement('ALTER TABLE scratch_protection.other_column ADD COLUMN id uuid');
        $otherColumn = str_replace('tenant_id =', 'id =', $own);
        foreach ($protect('scratch_protection.other_column', $otherColumn, $otherColumn) as $sql) {
            $migrator->statement($sql);
        }
        foreach ([...$protect('scratch_protection.open_read', 'true', $own), ...$protect('scratch_protection.open_write', $own, 'true')] as $sql) {
            $migrator->statement($sql);
        }
        foreach ([
            'ALTER TABLE scratch_protection.off DISABLE ROW LEVEL SECURITY',
            'ALTER TABLE scratch_protection.not_forced NO FORCE ROW LEVEL SECURITY',
            'ALTER TABLE scratch_protection.no_policy ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE scratch_protection.no_policy FORCE ROW LEVEL SECURITY',
            'CREATE POLICY loose ON scratch_protection.second FOR SELECT USING (true)',
            'ALTER TABLE scratch_protection.read_only ENABLE ROW LEVEL SECURITY',
            'ALTER TABLE scratch_protection.read_only FORCE ROW LEVEL SECURITY',
            "CREATE POLICY p ON scratch_protection.read_only FOR SELECT USING ({$own})",
        ] as $sql) {
            $migrator->statement($sql);
        }

        $noPolicy = 'no tenant policy for reading and writing';
        $second = 'another permissive policy';
        $bare = ['row-level security is off', 'row-level security is not forced', $noPolicy];
        expect(tenantTableProblems('scratch_protection'))->toBe([
            'bare_partition' => $bare,
            'good' => [],
            'no_policy' => [$noPolicy],
            'not_forced' => ['row-level security is not forced'],
            'nullable' => ['tenant_id may be null'],
            'off' => ['row-level security is off'],
            'open_read' => [$noPolicy, $second],
            'open_write' => [$noPolicy, $second],
            'other_column' => [$noPolicy, $second],
            'parent' => [],
            'read_only' => [$noPolicy, $second],
            'second' => [$second],
        ]);
    } finally {
        $migrator->rollBack();
    }
});

it('runs the application as a role that row-level security applies to', function (): void {
    /** @var list<object{role: string}> $current */
    $current = DB::select('SELECT current_user::text AS role');
    expect($current[0]->role)->toBe('app');

    // The role itself and every role it is a member of, directly or not.
    $loose = static fn (string $role): array => array_column(DB::connection('pgsql_migrator')->select("
        SELECT rolname::text AS name FROM pg_roles
        WHERE (rolsuper OR rolbypassrls) AND pg_has_role(?, oid, 'MEMBER') ORDER BY rolname
    ", [$role]), 'name');

    expect($loose('app'))->toBe([])
        ->and($loose('platform_admin'))->toContain('platform_admin'); // the check can see such a role
});
