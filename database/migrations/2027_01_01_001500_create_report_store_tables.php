<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Doc 15 FR-04 / T-02 (ADR 0060) — the historical tier's own store. Nothing here is a source of truth:
 * every row can be thrown away and built again from the tickets, messages and events it was read from.
 *
 *   report_touches          the durable to-do list: "this object changed, derive its facts again"
 *   report_facts            one row per counted thing, with its dimensions AT EVENT TIME (EC-04); what a
 *                           drill-down lists (BR-06). Kept 13 months (reports:prune).
 *   reports_aggregates      hour, day and month buckets per fact and dimension tuple; what every number is
 *                           read from (NFR-01). Kept for ever (Doc 01 NFR-07 "aggregated forever").
 *   report_state            per company: how far the projection is, the verified badge, the time zone used
 *   report_checks           what the nightly sampler looked at and found (NFR-06)
 *   report_team_memberships who was in which team WHEN. team_members keeps no history, so a trigger does (EC-04)
 *   report_calendars        each version of a business calendar with the time it began to count (EC-09)
 *   report_wait_estimates   the band a waiting customer was shown (FR-02 Live Chat honesty check)
 */
return new class extends Migration
{
    private const TABLES = [
        'report_touches', 'report_facts', 'reports_aggregates', 'report_state', 'report_checks',
        'report_team_memberships', 'report_calendars', 'report_wait_estimates',
    ];

    public function up(): void
    {
        DB::statement("SELECT set_config('app.tenant_id', '00000000-0000-0000-0000-000000000000', true)");

        DB::statement(<<<'SQL'
            CREATE TABLE report_touches (
                id          uuid NOT NULL PRIMARY KEY,
                tenant_id   uuid NOT NULL REFERENCES tenants (id),
                source_type text NOT NULL,
                source_id   text NOT NULL,
                seen_at     timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                failures    smallint NOT NULL DEFAULT 0,
                retry_at    timestamptz(6),
                CONSTRAINT report_touches_unique UNIQUE (tenant_id, source_type, source_id)
            )
        SQL);
        DB::statement('CREATE INDEX report_touches_order ON report_touches (tenant_id, seen_at)');

        $dimensions = <<<'SQL'
                department_id uuid,
                queue_id      uuid,
                team_ids      uuid[] NOT NULL DEFAULT '{}',
                agent_id      uuid,
                channel       text,
                language      text,
                priority      text,
                tags          text[] NOT NULL DEFAULT '{}',
                rg            boolean NOT NULL DEFAULT false,
                dims          jsonb NOT NULL DEFAULT '{}'::jsonb,
        SQL;

        DB::statement(<<<SQL
            CREATE TABLE report_facts (
                id              uuid NOT NULL PRIMARY KEY,
                tenant_id       uuid NOT NULL REFERENCES tenants (id),
                fact            text NOT NULL,
                source_type     text NOT NULL,
                source_id       text NOT NULL,
                occurred_at     timestamptz(6) NOT NULL,
                bucket          timestamptz(6) NOT NULL,
                value           numeric NOT NULL DEFAULT 1,
                {$dimensions}
                ticket_id       uuid,
                conversation_id uuid,
                ref_type        text,
                ref_id          text,
                row_hash        text NOT NULL
            )
        SQL);
        DB::statement('CREATE INDEX report_facts_bucket ON report_facts (tenant_id, fact, bucket)');
        DB::statement('CREATE INDEX report_facts_list ON report_facts (tenant_id, fact, occurred_at DESC, id DESC)');
        DB::statement('CREATE INDEX report_facts_source ON report_facts (tenant_id, source_type, source_id)');

        DB::statement(<<<SQL
            CREATE TABLE reports_aggregates (
                id         uuid NOT NULL PRIMARY KEY,
                tenant_id  uuid NOT NULL REFERENCES tenants (id),
                metric     text NOT NULL,
                grain      text NOT NULL,
                bucket     timestamptz(6) NOT NULL,
                {$dimensions}
                dims_hash  text NOT NULL,
                n          bigint NOT NULL,
                total      numeric NOT NULL,
                lowest     numeric,
                highest    numeric,
                dist       jsonb,
                updated_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                CONSTRAINT reports_aggregates_grain_check CHECK (grain IN ('hour', 'day', 'month')),
                CONSTRAINT reports_aggregates_unique UNIQUE (tenant_id, metric, grain, bucket, dims_hash)
            )
        SQL);
        // §12: the composite index of every read is the unique one above; departments are the hot dimension.
        DB::statement('CREATE INDEX reports_aggregates_department ON reports_aggregates (tenant_id, metric, grain, department_id, bucket) WHERE department_id IS NOT NULL');

        DB::statement(<<<'SQL'
            CREATE TABLE report_state (
                id         uuid NOT NULL PRIMARY KEY,
                tenant_id  uuid NOT NULL REFERENCES tenants (id),
                key        text NOT NULL,
                value      jsonb NOT NULL,
                updated_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                CONSTRAINT report_state_unique UNIQUE (tenant_id, key)
            )
        SQL);

        DB::statement(<<<'SQL'
            CREATE TABLE report_checks (
                id         uuid NOT NULL PRIMARY KEY,
                tenant_id  uuid NOT NULL REFERENCES tenants (id),
                checked    integer NOT NULL,
                drifted    integer NOT NULL,
                families   text[] NOT NULL DEFAULT '{}',
                details    jsonb NOT NULL DEFAULT '[]'::jsonb,
                ran_at     timestamptz(6) NOT NULL DEFAULT clock_timestamp()
            )
        SQL);
        DB::statement('CREATE INDEX report_checks_latest ON report_checks (tenant_id, ran_at DESC)');

        DB::statement(<<<'SQL'
            CREATE TABLE report_team_memberships (
                id         uuid NOT NULL PRIMARY KEY,
                tenant_id  uuid NOT NULL REFERENCES tenants (id),
                team_id    uuid NOT NULL,
                user_id    uuid NOT NULL,
                began_at   timestamptz(6) NOT NULL,
                ended_at   timestamptz(6)
            )
        SQL);
        DB::statement('CREATE INDEX report_team_memberships_user ON report_team_memberships (tenant_id, user_id, began_at)');
        DB::statement('CREATE UNIQUE INDEX report_team_memberships_live ON report_team_memberships (tenant_id, team_id, user_id) WHERE ended_at IS NULL');

        DB::statement(<<<'SQL'
            CREATE TABLE report_calendars (
                id          uuid NOT NULL PRIMARY KEY,
                tenant_id   uuid NOT NULL REFERENCES tenants (id),
                calendar_id uuid NOT NULL,
                name        text NOT NULL,
                snapshot    jsonb NOT NULL,
                began_at    timestamptz(6) NOT NULL
            )
        SQL);
        DB::statement('CREATE INDEX report_calendars_lineage ON report_calendars (tenant_id, calendar_id, began_at)');

        DB::statement(<<<'SQL'
            CREATE TABLE report_wait_estimates (
                id        uuid NOT NULL PRIMARY KEY,
                tenant_id uuid NOT NULL REFERENCES tenants (id),
                ticket_id uuid NOT NULL,
                queue_id  uuid NOT NULL,
                band      text NOT NULL,
                shown_at  timestamptz(6) NOT NULL,
                CONSTRAINT report_wait_estimates_unique UNIQUE (tenant_id, ticket_id, shown_at)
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
            // A derived store: the application may rebuild it, so it may delete from it.
            DB::statement("GRANT SELECT, INSERT, UPDATE, DELETE ON {$table} TO app");
        }
        // What was checked, and which bands were shown, is a record: written once.
        DB::statement('REVOKE UPDATE, DELETE ON report_checks FROM app');
        DB::statement('REVOKE UPDATE ON report_wait_estimates FROM app');

        // EC-04: membership history. A plain trigger (never SECURITY DEFINER): it writes with the rights and
        // inside the tenant of whoever changed the team.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION report_team_membership_history() RETURNS trigger
            LANGUAGE plpgsql
            AS $fn$
            BEGIN
                IF TG_OP = 'INSERT' THEN
                    INSERT INTO report_team_memberships (id, tenant_id, team_id, user_id, began_at)
                    VALUES (NEW.id, NEW.tenant_id, NEW.team_id, NEW.user_id, clock_timestamp())
                    ON CONFLICT DO NOTHING;
                    RETURN NEW;
                END IF;
                UPDATE report_team_memberships SET ended_at = clock_timestamp()
                 WHERE tenant_id = OLD.tenant_id AND team_id = OLD.team_id AND user_id = OLD.user_id AND ended_at IS NULL;
                RETURN OLD;
            END;
            $fn$;
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER report_team_membership_history_trigger
                AFTER INSERT OR DELETE ON team_members
                FOR EACH ROW
                EXECUTE FUNCTION report_team_membership_history()
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS report_team_membership_history_trigger ON team_members');
        DB::unprepared('DROP FUNCTION IF EXISTS report_team_membership_history()');
        foreach (array_reverse(self::TABLES) as $table) {
            Schema::dropIfExists($table);
        }
    }
};
