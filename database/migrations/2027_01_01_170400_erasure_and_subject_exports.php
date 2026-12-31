<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The two privacy workflows of Doc 17: a customer's data export (FR-14) and the erasure of a
 * customer's data (FR-15, FR-16).
 *
 * SEC-04 IN THE DATABASE. `erasure_requests_two_people` refuses a row whose requester also decided
 * it. No setting, no code path and no console can switch that off; the same person can still
 * cancel their own request, which decides nothing.
 */
return new class extends Migration
{
    private const TABLES = ['erasure_requests', 'erasure_stages', 'subject_exports'];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE customers ADD COLUMN erased_at timestamptz;

            CREATE TABLE erasure_requests (
                id uuid PRIMARY KEY,
                tenant_id uuid NOT NULL REFERENCES tenants (id),
                customer_id uuid NOT NULL REFERENCES customers (id),
                reference varchar(32) NOT NULL,
                source varchar(24) NOT NULL CHECK (source IN ('customer_request', 'regulator', 'operator_policy')),
                scope varchar(16) NOT NULL CHECK (scope IN ('full', 'conversations')),
                conversation_ids jsonb,
                merged_scope varchar(16) CHECK (merged_scope IN ('record_only', 'whole_family')),
                notes text NOT NULL,
                status varchar(16) NOT NULL DEFAULT 'requested'
                    CHECK (status IN ('requested', 'approved', 'running', 'failed', 'completed', 'rejected', 'canceled')),
                requested_by uuid NOT NULL REFERENCES users (id),
                requested_by_label text NOT NULL,
                requested_at timestamptz NOT NULL DEFAULT now(),
                review jsonb,
                retained jsonb,
                hold_decision jsonb,
                decided_by uuid REFERENCES users (id),
                decided_by_label text,
                decided_at timestamptz,
                decision_note text,
                canceled_at timestamptz,
                started_at timestamptz,
                completed_at timestamptz,
                report jsonb,
                report_key text,
                with_english_annex boolean NOT NULL DEFAULT true,
                CONSTRAINT erasure_requests_two_people CHECK (decided_by IS NULL OR decided_by <> requested_by),
                CONSTRAINT erasure_requests_decided CHECK (status IN ('requested', 'canceled') OR decided_by IS NOT NULL),
                CONSTRAINT erasure_requests_scope CHECK (scope <> 'conversations' OR jsonb_array_length(conversation_ids) > 0)
            );
            CREATE UNIQUE INDEX erasure_requests_one_open ON erasure_requests (tenant_id, customer_id)
                WHERE status IN ('requested', 'approved', 'running', 'failed');
            CREATE INDEX erasure_requests_list ON erasure_requests (tenant_id, requested_at DESC, id DESC);

            CREATE TABLE erasure_stages (
                id uuid PRIMARY KEY,
                tenant_id uuid NOT NULL REFERENCES tenants (id),
                erasure_request_id uuid NOT NULL REFERENCES erasure_requests (id),
                stage varchar(32) NOT NULL,
                position smallint NOT NULL,
                status varchar(16) NOT NULL DEFAULT 'waiting' CHECK (status IN ('waiting', 'running', 'done', 'failed')),
                before_counts jsonb,
                after_counts jsonb,
                erased integer NOT NULL DEFAULT 0,
                attempts smallint NOT NULL DEFAULT 0,
                error_reference varchar(32),
                started_at timestamptz,
                finished_at timestamptz,
                UNIQUE (erasure_request_id, stage)
            );

            CREATE TABLE subject_exports (
                id uuid PRIMARY KEY,
                tenant_id uuid NOT NULL REFERENCES tenants (id),
                customer_id uuid NOT NULL REFERENCES customers (id),
                requested_by uuid NOT NULL REFERENCES users (id),
                requested_by_label text NOT NULL,
                status varchar(16) NOT NULL DEFAULT 'queued' CHECK (status IN ('queued', 'running', 'ready', 'failed', 'expired')),
                stage varchar(32),
                counts jsonb,
                media jsonb,
                manifest jsonb,
                storage_key text,
                error_reference varchar(32),
                created_at timestamptz NOT NULL DEFAULT now(),
                started_at timestamptz,
                finished_at timestamptz,
                expires_at timestamptz
            );
            CREATE INDEX subject_exports_list ON subject_exports (tenant_id, created_at DESC, id DESC);
            CREATE INDEX subject_exports_customer ON subject_exports (tenant_id, customer_id);
            SQL);

        foreach (self::TABLES as $table) {
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
            DB::statement("CREATE POLICY tenant_isolation ON {$table}
                USING (tenant_id = current_setting('app.tenant_id')::uuid)
                WITH CHECK (tenant_id = current_setting('app.tenant_id')::uuid)");
            DB::statement("REVOKE DELETE, TRUNCATE ON {$table} FROM app");
        }
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS '.implode(', ', array_reverse(self::TABLES)));
        DB::statement('ALTER TABLE customers DROP COLUMN IF EXISTS erased_at');
    }
};
