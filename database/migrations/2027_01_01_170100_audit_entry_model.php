<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * @audit-change-control: Doc17-FR-01-FR-11-T-01 (ADR 0071)
 *
 * The audit entry as Doc 17 FR-01 describes it, in monthly partitions (T-01).
 *
 * NO ROW IS COPIED OR REWRITTEN. The table that exists becomes the first partition ("everything
 * until the end of this month") under a new parent with the same name, so every reader and writer
 * of `audit_log` goes on as before. The new columns are nullable or have a constant default, which
 * Postgres adds without touching the rows.
 *
 * WHO MAY DO WHAT. The application role inserts and reads, and it cannot name the two time columns:
 * the time of an entry is the database's. UPDATE, DELETE and TRUNCATE are gone for the platform
 * role as well, because it is the one role of the application that row-level security does not
 * hold. What is left is the owner of the tables, `migrator`, which only the retention job and
 * migrations use.
 *
 * Expand-contract (C-12): older code inserts the same columns as before and reads the same names.
 */
return new class extends Migration
{
    private const ACTORS = "('staff', 'customer', 'system', 'platform_admin', 'ai', 'api_key')";

    public function up(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE audit_log
                ADD COLUMN module varchar(48),
                ADD COLUMN visibility varchar(8) NOT NULL DEFAULT 'standard',
                ADD COLUMN object_label text,
                ADD COLUMN secondary_objects jsonb,
                ADD COLUMN old jsonb,
                ADD COLUMN new jsonb,
                ADD COLUMN reason text,
                ADD COLUMN on_behalf_of_type varchar(24),
                ADD COLUMN on_behalf_of_id uuid,
                ADD COLUMN on_behalf_of_label text,
                ADD COLUMN ip inet,
                ADD COLUMN user_agent text,
                ADD COLUMN corrects uuid,
                ADD COLUMN schema_violation boolean NOT NULL DEFAULT false
            SQL);
        // Whole seconds were rounded, also up: an entry could stand in the future, or in tomorrow's
        // seal. More precision does not rewrite the table.
        DB::statement('ALTER TABLE audit_log ALTER COLUMN occurred_at TYPE timestamptz, ALTER COLUMN created_at TYPE timestamptz');
        DB::statement('ALTER TABLE audit_log DROP CONSTRAINT audit_log_actor_type_check');
        DB::statement('ALTER TABLE audit_log ADD CONSTRAINT audit_log_actor_type_check CHECK (actor_type IN '.self::ACTORS.')');
        DB::statement("ALTER TABLE audit_log ADD CONSTRAINT audit_log_visibility_check CHECK (visibility IN ('standard', 'high'))");
        DB::statement('ALTER TABLE audit_log ADD CONSTRAINT audit_log_behalf_check CHECK (on_behalf_of_type IS NULL OR on_behalf_of_type IN '.self::ACTORS.')');

        // The table that exists becomes the first partition.
        DB::statement('ALTER TABLE audit_log RENAME TO audit_log_start');
        DB::statement('ALTER TABLE audit_log_start DROP CONSTRAINT audit_log_pkey');
        foreach (['tenant_occurred', 'entity', 'action_key', 'correlation_id'] as $index) {
            DB::statement("ALTER INDEX audit_log_{$index}_index RENAME TO audit_log_start_{$index}_index");
        }

        DB::statement('CREATE TABLE audit_log (LIKE audit_log_start INCLUDING DEFAULTS INCLUDING CONSTRAINTS) PARTITION BY RANGE (occurred_at)');
        DB::statement('ALTER TABLE audit_log ADD CONSTRAINT audit_log_pkey PRIMARY KEY (id, occurred_at)');
        DB::statement('ALTER TABLE audit_log ADD CONSTRAINT audit_log_tenant_id_foreign FOREIGN KEY (tenant_id) REFERENCES tenants (id)');

        DB::statement('CREATE INDEX audit_log_tenant_time ON audit_log (tenant_id, occurred_at DESC, id DESC)');
        DB::statement('CREATE INDEX audit_log_tenant_actor ON audit_log (tenant_id, actor_id, occurred_at DESC)');
        DB::statement('CREATE INDEX audit_log_tenant_behalf ON audit_log (tenant_id, on_behalf_of_id, occurred_at DESC) WHERE on_behalf_of_id IS NOT NULL');
        DB::statement('CREATE INDEX audit_log_tenant_action ON audit_log (tenant_id, action_key, occurred_at DESC)');
        DB::statement('CREATE INDEX audit_log_tenant_object ON audit_log (tenant_id, entity, entity_id, occurred_at DESC)');
        DB::statement('CREATE INDEX audit_log_tenant_trace ON audit_log (tenant_id, correlation_id)');
        DB::statement("CREATE INDEX audit_log_tenant_high ON audit_log (tenant_id, occurred_at DESC) WHERE visibility = 'high'");
        DB::statement('CREATE INDEX audit_log_secondary ON audit_log USING gin (secondary_objects jsonb_path_ops) WHERE secondary_objects IS NOT NULL');

        $this->protect('audit_log');

        // Old foreign key of the child: the parent's one takes its place when it is attached.
        $next = CarbonImmutable::now('UTC')->startOfMonth()->addMonth();
        DB::statement(sprintf(
            "ALTER TABLE audit_log ATTACH PARTITION audit_log_start FOR VALUES FROM (MINVALUE) TO ('%s')",
            $next->format('Y-m-d 00:00:00+00'),
        ));
        $this->closeForWriting('audit_log_start');

        // FS-05: the one table where a write failure would be an integrity event: six months ahead.
        for ($i = 0; $i < 6; $i++) {
            $month = $next->addMonths($i);
            $name = 'audit_log_'.$month->format('Y_m');
            DB::statement(sprintf(
                "CREATE TABLE %s PARTITION OF audit_log FOR VALUES FROM ('%s') TO ('%s')",
                $name,
                $month->format('Y-m-d 00:00:00+00'),
                $month->addMonth()->format('Y-m-d 00:00:00+00'),
            ));
            $this->protect($name);
            $this->closeForWriting($name);
        }
        DB::statement('CREATE TABLE audit_log_default PARTITION OF audit_log DEFAULT');
        $this->protect('audit_log_default');
        $this->closeForWriting('audit_log_default');

        DB::statement('REVOKE ALL ON audit_log FROM app, platform_admin');
        DB::statement('GRANT SELECT ON audit_log TO app');
        DB::statement(<<<'SQL'
            GRANT INSERT (id, tenant_id, action_key, entity, entity_id, actor_type, actor_id, actor_label, payload,
                correlation_id, module, visibility, object_label, secondary_objects, old, new, reason,
                on_behalf_of_type, on_behalf_of_id, on_behalf_of_label, ip, user_agent, corrects, schema_violation)
            ON audit_log TO app
            SQL);
        DB::statement('GRANT SELECT, INSERT ON audit_log TO platform_admin');
    }

    private function protect(string $table): void
    {
        DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
        DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
        DB::statement("CREATE POLICY tenant_isolation ON {$table}
            USING (tenant_id = current_setting('app.tenant_id')::uuid)
            WITH CHECK (tenant_id = current_setting('app.tenant_id')::uuid)");
    }

    /** A partition carries no write right of its own; the parent decides. */
    private function closeForWriting(string $partition): void
    {
        DB::statement("REVOKE ALL ON {$partition} FROM app, platform_admin");
        DB::statement("GRANT SELECT ON {$partition} TO app, platform_admin");
    }

    /** Nothing: a schema of the audit log is only ever rolled forward (FR-11). */
    /** Forward only: this moved the log into partitions and gave it a chain; undoing that would lose entries. */
    public function down(): void {}
};
