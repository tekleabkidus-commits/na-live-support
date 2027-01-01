<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * @audit-change-control: Doc17-FR-12-FR-13-T-03-T-04 (ADR 0071)
 *
 * The tamper evidence beside the audit log: one chain per company and UTC day, a seal per day,
 * the record of every check, and the outside anchors.
 *
 * `audit_chain_pending` is filled by a trigger in the same transaction as the entry. That is what
 * makes "no committed entry without a link" a fact of the database (NFR-05): whatever happens to
 * the writer, the row waits here until it is linked.
 *
 * The application role can add to the waiting list (through its own entries) and read the chain.
 * It cannot write a link, a seal or a check, so it cannot forge one.
 *
 * Entries from before this migration are linked by the first run of the writer, and the seals of
 * their days say so (`retroactive`): a chain cannot speak for the time before it began.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE audit_chain_pending (
                seq bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                tenant_id uuid NOT NULL,
                audit_id uuid NOT NULL,
                occurred_at timestamptz NOT NULL,
                adopted boolean NOT NULL DEFAULT false
            );
            CREATE INDEX audit_chain_pending_lane ON audit_chain_pending (tenant_id, seq);

            CREATE OR REPLACE FUNCTION audit_log_enqueue_link() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                INSERT INTO audit_chain_pending (tenant_id, audit_id, occurred_at) VALUES (NEW.tenant_id, NEW.id, NEW.occurred_at);
                RETURN NULL;
            END $$;
            GRANT EXECUTE ON FUNCTION audit_log_enqueue_link() TO app, platform_admin;
            CREATE TRIGGER audit_log_enqueue_link AFTER INSERT ON audit_log
                FOR EACH ROW EXECUTE FUNCTION audit_log_enqueue_link();

            CREATE TABLE audit_chain (
                tenant_id uuid NOT NULL,
                chain_day date NOT NULL,
                position integer NOT NULL CHECK (position > 0),
                audit_id uuid NOT NULL,
                occurred_at timestamptz NOT NULL,
                canon_version smallint NOT NULL,
                entry_hash char(64) NOT NULL,
                chain_hash char(64) NOT NULL,
                next_version smallint,
                next_entry_hash char(64),
                next_chain_hash char(64),
                chained_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (tenant_id, chain_day, position)
            ) PARTITION BY RANGE (chain_day);
            CREATE INDEX audit_chain_entry ON audit_chain (tenant_id, audit_id);

            CREATE TABLE audit_day_seals (
                id uuid PRIMARY KEY,
                tenant_id uuid NOT NULL REFERENCES tenants (id),
                day date NOT NULL,
                entry_count integer NOT NULL CHECK (entry_count >= 0),
                final_hash char(64) NOT NULL,
                canon_version smallint NOT NULL,
                next_version smallint,
                next_final_hash char(64),
                prev_seal_hash char(64),
                seal_hash char(64) NOT NULL,
                retroactive boolean NOT NULL DEFAULT false,
                sealed_at timestamptz NOT NULL DEFAULT now(),
                expired_at timestamptz,
                expired_count integer,
                UNIQUE (tenant_id, day)
            );

            CREATE TABLE audit_verifications (
                id uuid PRIMARY KEY,
                tenant_id uuid NOT NULL REFERENCES tenants (id),
                trigger varchar(16) NOT NULL CHECK (trigger IN ('nightly', 'command', 'export', 'erasure', 'retention')),
                status varchar(16) NOT NULL CHECK (status IN ('ok', 'mismatch', 'pending')),
                day_from date NOT NULL,
                day_to date NOT NULL,
                days_checked integer NOT NULL,
                entries_checked integer NOT NULL,
                break_day date,
                break_position integer,
                break_audit_id uuid,
                break_kind varchar(32),
                report jsonb NOT NULL,
                checked_at timestamptz NOT NULL DEFAULT now()
            );
            CREATE INDEX audit_verifications_recent ON audit_verifications (tenant_id, checked_at DESC);

            CREATE TABLE audit_anchors (
                id uuid PRIMARY KEY,
                tenant_id uuid NOT NULL REFERENCES tenants (id),
                day date NOT NULL,
                driver varchar(16) NOT NULL CHECK (driver IN ('http', 's3')),
                seal_hash char(64) NOT NULL,
                status varchar(16) NOT NULL DEFAULT 'waiting' CHECK (status IN ('waiting', 'anchored')),
                attempts integer NOT NULL DEFAULT 0,
                reference text,
                last_error text,
                next_attempt_at timestamptz NOT NULL DEFAULT now(),
                anchored_at timestamptz,
                created_at timestamptz NOT NULL DEFAULT now(),
                UNIQUE (tenant_id, day, driver)
            );
            CREATE INDEX audit_anchors_waiting ON audit_anchors (next_attempt_at) WHERE status = 'waiting';
            SQL);

        $first = CarbonImmutable::now('UTC')->startOfMonth()->addMonth();
        DB::statement(sprintf("CREATE TABLE audit_chain_start PARTITION OF audit_chain FOR VALUES FROM (MINVALUE) TO ('%s')", $first->format('Y-m-d')));
        $partitions = ['audit_chain_start'];
        for ($i = 0; $i < 6; $i++) {
            $month = $first->addMonths($i);
            $partitions[] = $name = 'audit_chain_'.$month->format('Y_m');
            DB::statement(sprintf("CREATE TABLE %s PARTITION OF audit_chain FOR VALUES FROM ('%s') TO ('%s')", $name, $month->format('Y-m-d'), $month->addMonth()->format('Y-m-d')));
        }
        DB::statement('CREATE TABLE audit_chain_default PARTITION OF audit_chain DEFAULT');
        $partitions[] = 'audit_chain_default';

        foreach (['audit_chain_pending', 'audit_chain', 'audit_day_seals', 'audit_verifications', 'audit_anchors', ...$partitions] as $table) {
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
            DB::statement("CREATE POLICY tenant_isolation ON {$table}
                USING (tenant_id = current_setting('app.tenant_id')::uuid)
                WITH CHECK (tenant_id = current_setting('app.tenant_id')::uuid)");
            DB::statement("REVOKE ALL ON {$table} FROM app, platform_admin");
            DB::statement("GRANT SELECT ON {$table} TO app, platform_admin");
        }
        DB::statement('GRANT INSERT ON audit_chain_pending TO app');
        DB::statement('GRANT INSERT, DELETE ON audit_chain_pending TO platform_admin');
        DB::statement('GRANT INSERT ON audit_chain, audit_day_seals, audit_verifications TO platform_admin');
        DB::statement('GRANT INSERT, UPDATE ON audit_anchors TO platform_admin');
    }

    /** Nothing: a schema of the audit log is only ever rolled forward (FR-11). */
    /** Forward only: this moved the log into partitions and gave it a chain; undoing that would lose entries. */
    public function down(): void {}
};
