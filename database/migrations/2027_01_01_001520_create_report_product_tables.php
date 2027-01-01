<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 15 §4.3–4.6 — what people make in Reports.
 *
 *   report_preferences   filters kept per person and report, pinned and last opened (§8)
 *   report_dashboards    name, widgets on the 12-column grid, sharing, TV settings (FR-13, T-07)
 *   report_tv_screens    a display-only pass for one dashboard on one wall (FR-12, SEC-04); only the hash is kept
 *   report_exports       one file being made or made: what was asked, with which rights, how far (FR-16, NFR-05)
 *   report_schedules     the same, on a calendar, with the owner's scope frozen at save (FR-17, T-05)
 *   report_deliveries    what became of each due time, gaps included (§8, FS-04) — written once
 */
return new class extends Migration
{
    private const TABLES = ['report_preferences', 'report_dashboards', 'report_tv_screens', 'report_schedules', 'report_exports', 'report_deliveries'];

    public function up(): void
    {
        DB::statement("SELECT set_config('app.tenant_id', '00000000-0000-0000-0000-000000000000', true)");

        DB::statement(<<<'SQL'
            CREATE TABLE report_preferences (
                id          uuid NOT NULL PRIMARY KEY,
                tenant_id   uuid NOT NULL REFERENCES tenants (id),
                user_id     uuid NOT NULL REFERENCES users (id),
                report      text NOT NULL,
                filters     jsonb NOT NULL DEFAULT '{}'::jsonb,
                pinned      boolean NOT NULL DEFAULT false,
                opened_at   timestamptz(6),
                created_at  timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                updated_at  timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                CONSTRAINT report_preferences_unique UNIQUE (tenant_id, user_id, report)
            )
        SQL);

        DB::statement(<<<'SQL'
            CREATE TABLE report_dashboards (
                id          uuid NOT NULL PRIMARY KEY,
                tenant_id   uuid NOT NULL REFERENCES tenants (id),
                owner_id    uuid NOT NULL REFERENCES users (id),
                name        text NOT NULL,
                widgets     jsonb NOT NULL DEFAULT '[]'::jsonb,
                sharing     text NOT NULL DEFAULT 'private',
                team_ids    uuid[] NOT NULL DEFAULT '{}',
                tv          jsonb NOT NULL DEFAULT '{}'::jsonb,
                version     integer NOT NULL DEFAULT 1,
                deleted_at  timestamptz(6),
                created_at  timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                updated_at  timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                CONSTRAINT report_dashboards_sharing_check CHECK (sharing IN ('private', 'team', 'tenant')),
                CONSTRAINT report_dashboards_name_check CHECK (length(btrim(name)) BETWEEN 1 AND 120)
            )
        SQL);
        DB::statement('CREATE INDEX report_dashboards_owner ON report_dashboards (tenant_id, owner_id) WHERE deleted_at IS NULL');

        DB::statement(<<<'SQL'
            CREATE TABLE report_tv_screens (
                id           uuid NOT NULL PRIMARY KEY,
                tenant_id    uuid NOT NULL REFERENCES tenants (id),
                dashboard_id uuid REFERENCES report_dashboards (id),
                created_by   uuid NOT NULL REFERENCES users (id),
                label        text NOT NULL,
                token_hash   character(64) NOT NULL,
                expires_at   timestamptz(6) NOT NULL,
                last_seen_at timestamptz(6),
                revoked_at   timestamptz(6),
                created_at   timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                CONSTRAINT report_tv_screens_token UNIQUE (token_hash)
            )
        SQL);

        DB::statement(<<<'SQL'
            CREATE TABLE report_schedules (
                id            uuid NOT NULL PRIMARY KEY,
                tenant_id     uuid NOT NULL REFERENCES tenants (id),
                owner_id      uuid NOT NULL REFERENCES users (id),
                name          text NOT NULL,
                target        text NOT NULL,
                dashboard_id  uuid REFERENCES report_dashboards (id),
                filters       jsonb NOT NULL DEFAULT '{}'::jsonb,
                format        text NOT NULL,
                cadence       text NOT NULL,
                run_time      text NOT NULL,
                run_day       smallint,
                recipients    jsonb NOT NULL DEFAULT '{}'::jsonb,
                owner_scope   jsonb NOT NULL,
                state         text NOT NULL DEFAULT 'active',
                paused_reason text,
                paused_detail jsonb,
                next_run_at   timestamptz(6),
                last_run_at   timestamptz(6),
                deleted_at    timestamptz(6),
                created_at    timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                updated_at    timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                CONSTRAINT report_schedules_format_check CHECK (format IN ('pdf', 'xlsx', 'csv')),
                CONSTRAINT report_schedules_cadence_check CHECK (cadence IN ('daily', 'weekly', 'monthly')),
                CONSTRAINT report_schedules_state_check CHECK (state IN ('active', 'paused')),
                CONSTRAINT report_schedules_time_check CHECK (run_time ~ '^([01][0-9]|2[0-3]):[0-5][0-9]$'),
                CONSTRAINT report_schedules_reason_check CHECK ((state = 'paused') = (paused_reason IS NOT NULL))
            )
        SQL);
        DB::statement("CREATE INDEX report_schedules_due ON report_schedules (tenant_id, next_run_at) WHERE state = 'active' AND deleted_at IS NULL");

        DB::statement(<<<'SQL'
            CREATE TABLE report_exports (
                id           uuid NOT NULL PRIMARY KEY,
                tenant_id    uuid NOT NULL REFERENCES tenants (id),
                requested_by uuid NOT NULL REFERENCES users (id),
                schedule_id  uuid REFERENCES report_schedules (id),
                target       text NOT NULL,
                dashboard_id uuid REFERENCES report_dashboards (id),
                format       text NOT NULL,
                params       jsonb NOT NULL DEFAULT '{}'::jsonb,
                scope        jsonb NOT NULL,
                written_scope jsonb,
                language     text NOT NULL DEFAULT 'en',
                state        text NOT NULL DEFAULT 'queued',
                progress     smallint NOT NULL DEFAULT 0,
                attempts     smallint NOT NULL DEFAULT 0,
                path         text,
                file_name    text,
                bytes        bigint,
                row_count    bigint,
                skipped      jsonb NOT NULL DEFAULT '[]'::jsonb,
                reference    text NOT NULL,
                failure      text,
                expires_at   timestamptz(6),
                started_at   timestamptz(6),
                finished_at  timestamptz(6),
                created_at   timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                CONSTRAINT report_exports_format_check CHECK (format IN ('pdf', 'xlsx', 'csv')),
                CONSTRAINT report_exports_state_check CHECK (state IN ('queued', 'running', 'done', 'failed', 'refused', 'canceled')),
                CONSTRAINT report_exports_progress_check CHECK (progress BETWEEN 0 AND 100)
            )
        SQL);
        DB::statement('CREATE INDEX report_exports_mine ON report_exports (tenant_id, requested_by, created_at DESC)');

        DB::statement(<<<'SQL'
            CREATE TABLE report_deliveries (
                id          uuid NOT NULL PRIMARY KEY,
                tenant_id   uuid NOT NULL REFERENCES tenants (id),
                schedule_id uuid NOT NULL REFERENCES report_schedules (id),
                export_id   uuid REFERENCES report_exports (id),
                due_at      timestamptz(6) NOT NULL,
                outcome     text NOT NULL,
                reason      text,
                recipients  jsonb NOT NULL DEFAULT '[]'::jsonb,
                created_at  timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                CONSTRAINT report_deliveries_outcome_check CHECK (outcome IN ('delivered', 'failed', 'missed')),
                CONSTRAINT report_deliveries_once UNIQUE (tenant_id, schedule_id, due_at)
            )
        SQL);

        foreach (self::TABLES as $table) {
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
            DB::statement(<<<SQL
                CREATE POLICY tenant_isolation ON {$table}
                    USING (tenant_id = current_setting('app.tenant_id')::uuid)
                    WITH CHECK (tenant_id = current_setting('app.tenant_id')::uuid)
                SQL);
            DB::statement("REVOKE DELETE ON {$table} FROM app");
            DB::statement("GRANT SELECT, INSERT, UPDATE ON {$table} TO app");
        }
        // History is written once; the frozen scope of a file never changes after the request (SEC-03).
        DB::statement('REVOKE UPDATE ON report_deliveries FROM app');
        DB::statement('REVOKE UPDATE ON report_exports FROM app');
        DB::statement('GRANT UPDATE (written_scope, state, progress, attempts, path, file_name, bytes, row_count, skipped, failure, expires_at, started_at, finished_at) ON report_exports TO app');
    }

    public function down(): void
    {
        foreach (array_reverse(self::TABLES) as $table) {
            Schema::dropIfExists($table);
        }
    }
};
