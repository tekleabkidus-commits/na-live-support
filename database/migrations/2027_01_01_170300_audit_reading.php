<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * What readers of the audit log leave behind (Doc 17 FR-06, FR-09, FR-10, FR-17): counts of what
 * they looked at, saved investigations, legal holds and exports. Nothing here is hard-deleted by
 * the application (BR-02 of Doc 01).
 */
return new class extends Migration
{
    private const TABLES = ['audit_access_counts', 'audit_investigations', 'audit_investigation_views', 'audit_holds', 'audit_exports'];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE audit_access_counts (
                tenant_id uuid NOT NULL REFERENCES tenants (id),
                user_id uuid NOT NULL REFERENCES users (id),
                day date NOT NULL,
                high_entries integer NOT NULL DEFAULT 0,
                requests integer NOT NULL DEFAULT 0,
                oldest_day date,
                summarized_at timestamptz,
                PRIMARY KEY (tenant_id, user_id, day)
            );
            CREATE INDEX audit_access_counts_open ON audit_access_counts (day) WHERE summarized_at IS NULL;

            CREATE TABLE audit_investigations (
                id uuid PRIMARY KEY,
                tenant_id uuid NOT NULL REFERENCES tenants (id),
                owner_id uuid NOT NULL REFERENCES users (id),
                name varchar(120) NOT NULL,
                filters jsonb NOT NULL,
                shared boolean NOT NULL DEFAULT false,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                deleted_at timestamptz
            );
            CREATE INDEX audit_investigations_list ON audit_investigations (tenant_id, owner_id) WHERE deleted_at IS NULL;

            CREATE TABLE audit_investigation_views (
                tenant_id uuid NOT NULL REFERENCES tenants (id),
                investigation_id uuid NOT NULL REFERENCES audit_investigations (id),
                user_id uuid NOT NULL REFERENCES users (id),
                last_viewed_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY (tenant_id, investigation_id, user_id)
            );

            CREATE TABLE audit_holds (
                id uuid PRIMARY KEY,
                tenant_id uuid NOT NULL REFERENCES tenants (id),
                scope varchar(16) NOT NULL CHECK (scope IN ('tenant', 'actor', 'object', 'range')),
                actor_id uuid,
                object_type varchar(64),
                object_id uuid,
                object_label text,
                starts_on date,
                ends_on date,
                reason text NOT NULL CHECK (length(btrim(reason)) >= 5),
                created_by uuid NOT NULL REFERENCES users (id),
                created_by_label text NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                released_at timestamptz,
                released_by uuid REFERENCES users (id),
                released_by_label text,
                release_reason text,
                CONSTRAINT audit_holds_scope_fields CHECK (
                    (scope <> 'actor' OR actor_id IS NOT NULL)
                    AND (scope <> 'object' OR (object_type IS NOT NULL AND object_id IS NOT NULL))
                    AND (scope <> 'range' OR (starts_on IS NOT NULL AND ends_on IS NOT NULL AND ends_on >= starts_on))
                ),
                CONSTRAINT audit_holds_release_fields CHECK (released_at IS NULL OR (released_by IS NOT NULL AND length(btrim(release_reason)) >= 5))
            );
            CREATE INDEX audit_holds_active ON audit_holds (tenant_id, created_at DESC) WHERE released_at IS NULL;

            CREATE TABLE audit_exports (
                id uuid PRIMARY KEY,
                tenant_id uuid NOT NULL REFERENCES tenants (id),
                requested_by uuid NOT NULL REFERENCES users (id),
                requested_by_label text NOT NULL,
                source varchar(24) NOT NULL CHECK (source IN ('filters', 'investigation', 'object', 'verification')),
                formats jsonb NOT NULL,
                params jsonb NOT NULL,
                with_verification boolean NOT NULL DEFAULT false,
                status varchar(16) NOT NULL DEFAULT 'queued' CHECK (status IN ('queued', 'running', 'ready', 'failed', 'expired')),
                entry_count integer,
                storage_key text,
                manifest jsonb,
                error_reference varchar(32),
                created_at timestamptz NOT NULL DEFAULT now(),
                started_at timestamptz,
                finished_at timestamptz,
                expires_at timestamptz
            );
            CREATE INDEX audit_exports_list ON audit_exports (tenant_id, created_at DESC, id DESC);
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
    }
};
