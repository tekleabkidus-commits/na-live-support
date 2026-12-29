<?php

declare(strict_types=1);

use App\Domain\Ai\DecisionLog\AiDecisionPartitions;
use App\Domain\Conversations\Storage\MessagePartitions;
use App\Support\Events\EventPartitions;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * ONE RULE, read from the catalogue and never from a list of names:
 *
 *   a partition holds no write right for the application role, at table or at
 *   column level, that its parent table lacks.
 *
 * The parent is where a table's rights are decided (which columns the application
 * may insert, which it may update, that it may not delete). A partition is a table
 * of its own with rights of its own. So the rule is held in three places: the migration
 * for the partitions that exist, the three makers for the months they create, and
 * this file for every partitioned table there is or will be.
 *
 * Reading a partition directly is not touched here: row-level security governs it,
 * and RlsCoverageTest holds that no partition is ever without it.
 */

/**
 * Every write right the application role holds on a partition and not on its parent.
 *
 * @return list<string> e.g. "events_2027_01: UPDATE on the whole table", "x_p: INSERT (created_at)"
 */
function partitionWriteRightsBeyondParent(): array
{
    /** @var list<object{finding: string}> $rows */
    $rows = DB::connection('pgsql_platform')->select(<<<'SQL'
        WITH pairs AS (
            SELECT child.oid AS child, parent.oid AS parent, child.relname AS child_name
            FROM pg_inherits i
            JOIN pg_class parent ON parent.oid = i.inhparent AND parent.relkind = 'p'
            JOIN pg_class child ON child.oid = i.inhrelid
            JOIN pg_namespace n ON n.oid = child.relnamespace AND n.nspname = 'public'
        )
        SELECT format('%s: %s on the whole table', p.child_name, r.priv) AS finding
        FROM pairs p
        CROSS JOIN unnest(ARRAY['INSERT', 'UPDATE', 'DELETE', 'TRUNCATE']) AS r(priv)
        WHERE has_table_privilege('app', p.child, r.priv)
          AND NOT has_table_privilege('app', p.parent, r.priv)
        UNION ALL
        SELECT format('%s: %s (%s)', p.child_name, r.priv, a.attname)
        FROM pairs p
        JOIN pg_attribute a ON a.attrelid = p.child AND a.attnum > 0 AND NOT a.attisdropped
        CROSS JOIN unnest(ARRAY['INSERT', 'UPDATE']) AS r(priv)
        LEFT JOIN pg_attribute pa ON pa.attrelid = p.parent AND pa.attname = a.attname AND NOT pa.attisdropped
        WHERE has_column_privilege('app', p.child, a.attnum, r.priv)
          AND NOT has_table_privilege('app', p.child, r.priv)
          AND (pa.attnum IS NULL OR NOT has_column_privilege('app', p.parent, pa.attnum, r.priv))
        ORDER BY 1
        SQL);

    return array_map(static fn (object $row): string => $row->finding, $rows);
}

/**
 * Every partition of every partitioned table, with one column its parent does not
 * let the application insert and one it does not let it update (null: none such).
 *
 * @return list<object{partition: string, parent: string, no_insert: ?string, no_update: ?string, parent_deletes: bool}>
 */
function partitionsWithARefusedColumn(): array
{
    /** @var list<object{partition: string, parent: string, no_insert: ?string, no_update: ?string, parent_deletes: bool}> $rows */
    $rows = DB::connection('pgsql_platform')->select(<<<'SQL'
        SELECT child.relname AS partition, parent.relname AS parent,
               (SELECT min(a.attname::text) FROM pg_attribute a
                 WHERE a.attrelid = parent.oid AND a.attnum > 0 AND NOT a.attisdropped AND a.attgenerated = ''
                   AND NOT has_column_privilege('app', parent.oid, a.attnum, 'INSERT')) AS no_insert,
               (SELECT min(a.attname::text) FROM pg_attribute a
                 WHERE a.attrelid = parent.oid AND a.attnum > 0 AND NOT a.attisdropped AND a.attgenerated = ''
                   AND NOT has_column_privilege('app', parent.oid, a.attnum, 'UPDATE')) AS no_update,
               has_table_privilege('app', parent.oid, 'DELETE') AS parent_deletes
        FROM pg_inherits i
        JOIN pg_class parent ON parent.oid = i.inhparent AND parent.relkind = 'p'
        JOIN pg_class child ON child.oid = i.inhrelid
        JOIN pg_namespace n ON n.oid = child.relnamespace AND n.nspname = 'public'
        ORDER BY 1
        SQL);

    return $rows;
}

/** The SQLSTATE of a statement run as the application role, or null when it was allowed. */
function sqlStateAsApp(string $sql): ?string
{
    try {
        DB::connection('pgsql')->transaction(static fn () => DB::connection('pgsql')->statement($sql));
    } catch (QueryException $refused) {
        return (string) $refused->getCode();
    }

    return null;
}

it('finds partitioned tables to walk — an empty catalogue would make every check below pass on nothing', function (): void {
    $parents = array_values(array_unique(array_map(static fn (object $row): string => $row->parent, partitionsWithARefusedColumn())));

    expect($parents)->toContain('events', 'messages', 'ai_decisions', 'kb_chunks')
        ->and(count(partitionsWithARefusedColumn()))->toBeGreaterThanOrEqual(12);
});

it('on the migrated database: no partition holds a write right for the application role that its parent lacks, table and column level', function (): void {
    expect(partitionWriteRightsBeyondParent())->toBe([]);
});

it('a month that a maker creates holds no write right its parent lacks', function (string $maker): void {
    // A fixed month far ahead of every real window (never the clock): the maker
    // creates it and the following months, all new, all removed again below.
    $from = CarbonImmutable::parse('2031-05-01 00:00:00', 'UTC');
    $created = [];

    try {
        /** @var EventPartitions|MessagePartitions|AiDecisionPartitions $partitions */
        $partitions = app($maker);
        $created = $partitions->ensureFutureMonths($from);

        expect($created)->not->toBe([])
            ->and($created)->toContain($partitions->nameFor($from))
            ->and(partitionWriteRightsBeyondParent())->toBe([]);
    } finally {
        foreach ($created as $name) {
            // A messages partition is referenced by other tables: the suite's own
            // helper detaches it first.
            str_starts_with($name, 'messages_')
                ? removeMessagesPartition($name)
                : DB::connection('pgsql_migrator')->statement(sprintf('DROP TABLE IF EXISTS %s', $name));
        }
    }
})->with([
    'events' => [EventPartitions::class],
    'messages' => [MessagePartitions::class],
    'ai_decisions' => [AiDecisionPartitions::class],
]);

it('refuses a real write into a partition by its name, as the application role: insert, update and delete', function (): void {
    $tenant = createTenant();
    bindTenant($tenant);
    $attempts = 0;
    $allowed = [];

    foreach (partitionsWithARefusedColumn() as $row) {
        $tries = [];

        if ($row->no_insert !== null) {
            $tries['insert'] = sprintf('INSERT INTO %s (%s) VALUES (DEFAULT)', $row->partition, $row->no_insert);
        }
        if ($row->no_update !== null) {
            $tries['update'] = sprintf('UPDATE %1$s SET %2$s = %2$s WHERE false', $row->partition, $row->no_update);
        }
        if (! $row->parent_deletes) {
            $tries['delete'] = sprintf('DELETE FROM %s WHERE false', $row->partition);
        }

        foreach ($tries as $kind => $sql) {
            $attempts++;

            // 42501 = insufficient_privilege. Any other outcome — allowed, or refused
            // for another reason further down the line — is not the refusal meant here.
            if (sqlStateAsApp($sql) !== '42501') {
                $allowed[] = sprintf('%s into %s (%s)', $kind, $row->partition, $sql);
            }
        }
    }

    // Three kinds on each monthly partition of the three tables at the least.
    expect($attempts)->toBeGreaterThanOrEqual(36)
        ->and($allowed)->toBe([]);
});

it('a partitioned table nobody has heard of yet is walked too: its fresh partition with default rights is reported', function (): void {
    $migrator = DB::connection('pgsql_migrator');

    try {
        $migrator->statement('CREATE TABLE zz_fourth_partitioned (id integer NOT NULL, tenant_id uuid, created_at date NOT NULL) PARTITION BY RANGE (created_at)');
        $migrator->statement('REVOKE INSERT, UPDATE, DELETE ON zz_fourth_partitioned FROM app');
        $migrator->statement('GRANT INSERT (id, tenant_id) ON zz_fourth_partitioned TO app');
        $migrator->statement("CREATE TABLE zz_fourth_partitioned_2031_05 PARTITION OF zz_fourth_partitioned FOR VALUES FROM ('2031-05-01') TO ('2031-06-01')");

        expect(partitionWriteRightsBeyondParent())->toBe([
            'zz_fourth_partitioned_2031_05: DELETE on the whole table',
            'zz_fourth_partitioned_2031_05: INSERT on the whole table',
            'zz_fourth_partitioned_2031_05: UPDATE on the whole table',
        ]);

        // Column level alone is seen as well: the whole-table rights go, one column
        // right more than the parent's stays.
        $migrator->statement('REVOKE INSERT, UPDATE, DELETE ON zz_fourth_partitioned_2031_05 FROM app');
        $migrator->statement('GRANT INSERT (id, tenant_id, created_at), UPDATE (id) ON zz_fourth_partitioned_2031_05 TO app');

        expect(partitionWriteRightsBeyondParent())->toBe([
            'zz_fourth_partitioned_2031_05: INSERT (created_at)',
            'zz_fourth_partitioned_2031_05: UPDATE (id)',
        ]);

        // Exactly the parent's rights: nothing to report.
        $migrator->statement('REVOKE INSERT, UPDATE, DELETE ON zz_fourth_partitioned_2031_05 FROM app');
        $migrator->statement('GRANT INSERT (id, tenant_id) ON zz_fourth_partitioned_2031_05 TO app');

        expect(partitionWriteRightsBeyondParent())->toBe([]);
    } finally {
        $migrator->statement('DROP TABLE IF EXISTS zz_fourth_partitioned');
    }
});
