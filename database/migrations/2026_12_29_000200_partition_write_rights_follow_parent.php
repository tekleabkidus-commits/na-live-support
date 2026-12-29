<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A partition holds no write right for the application role, at table or at column
 * level, that its parent table lacks.
 *
 * A table's rights are decided on the parent: which columns the application may insert,
 * which it may update, that it may not delete. A partition is a table of its own with
 * rights of its own. This migration walks every partition of every partitioned table in
 * the catalogue (pg_inherits — no list of names) and, where a partition's rights differ
 * upwards from its parent's, takes INSERT, UPDATE and DELETE from the application role
 * there. At table level that takes the column rights of the same kind
 * too. Nothing is given back: PostgreSQL checks the parent's rights alone when a
 * statement names the parent, and every write of the application names the parent.
 *
 * A partition that holds exactly its parent's rights (kb_chunks, granted so on purpose
 * and held by KbGrantPhysicsTest) is left as it is. SELECT is not touched: row-level
 * security governs a direct read.
 *
 * The three makers (EventPartitions, MessagePartitions, AiDecisionPartitions) do the
 * same for every month they create; tests/Isolation/PartitionWriteRightsTest.php holds
 * the rule for every partitioned table there is or will be.
 *
 * Expand-contract (C-12): no table, column or row changes. Older code keeps working,
 * because it never wrote to a partition by name.
 */
return new class extends Migration
{
    public function up(): void
    {
        /** @var list<object{partition: string}> $rows */
        $rows = DB::select(<<<'SQL'
            SELECT DISTINCT format('%I.%I', n.nspname, child.relname) AS partition
            FROM pg_inherits i
            JOIN pg_class parent ON parent.oid = i.inhparent AND parent.relkind = 'p'
            JOIN pg_class child ON child.oid = i.inhrelid
            JOIN pg_namespace n ON n.oid = child.relnamespace AND n.nspname = 'public'
            WHERE EXISTS (
                    SELECT 1 FROM unnest(ARRAY['INSERT', 'UPDATE', 'DELETE']) AS r(priv)
                    WHERE has_table_privilege('app', child.oid, r.priv)
                      AND NOT has_table_privilege('app', parent.oid, r.priv)
                )
               OR EXISTS (
                    SELECT 1
                    FROM pg_attribute a
                    CROSS JOIN unnest(ARRAY['INSERT', 'UPDATE']) AS r(priv)
                    LEFT JOIN pg_attribute pa ON pa.attrelid = parent.oid AND pa.attname = a.attname AND NOT pa.attisdropped
                    WHERE a.attrelid = child.oid AND a.attnum > 0 AND NOT a.attisdropped
                      AND has_column_privilege('app', child.oid, a.attnum, r.priv)
                      AND (pa.attnum IS NULL OR NOT has_column_privilege('app', parent.oid, pa.attnum, r.priv))
                )
            ORDER BY 1
            SQL);

        foreach ($rows as $row) {
            DB::statement(sprintf('REVOKE INSERT, UPDATE, DELETE ON %s FROM app', $row->partition));
        }
    }

    /**
     * Nothing. Giving the rights back would only put a partition above its parent again,
     * and no code needs them.
     */
    public function down(): void {}
};
