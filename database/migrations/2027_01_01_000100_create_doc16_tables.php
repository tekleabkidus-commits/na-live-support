<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Doc 16: the tables behind the module switches, the notification layers, the text
 * manager, the theme and the configuration file.
 *
 * Expand only (C-12): every table is new, nothing that exists changes shape. Each one is
 * tenant-scoped with forced row security (C-02, N-01), has a UUIDv7 key the application
 * supplies (C-01) and takes its times from the database clock (C-11).
 *
 * WHAT THE APP ROLE MAY WRITE is stated table by table at the end, and three of the lines
 * carry a rule of the document:
 *   - `theme_versions` can be inserted and never changed or removed: the history is
 *     append-only (B7-S20), so a rollback is a new row by physics.
 *   - `tenant_feature_flags` and `parked_module_work` have no DELETE: a switch hides and
 *     never destroys (BR-04, N-19), and what waits behind one cannot be lost.
 *   - `translation_overrides`, `translation_hits` and `theme_drafts` keep DELETE: a reset
 *     removes the override (the tenant_settings idiom), counts age out, and a published
 *     draft is gone.
 */
return new class extends Migration
{
    /** @var array<string, array{insert: string, update: string, delete: bool}> */
    private const GRANTS = [
        'tenant_feature_flags' => [
            'insert' => 'id, tenant_id, feature_key, is_on, changed_by, reason, cascade_from',
            'update' => 'is_on, changed_by, changed_at, reason, cascade_from',
            'delete' => false,
        ],
        'parked_module_work' => [
            'insert' => 'id, tenant_id, feature_key, work_class, event_id, reference',
            // The content goes away the moment the work is handed out: a customer's words are not kept twice.
            'update' => 'feature_key, reference, released_at, handed_out_at',
            'delete' => false,
        ],
        'notification_role_defaults' => [
            'insert' => 'id, tenant_id, role_id, family, channel, is_on, is_mandated, mandate_reason, mandated_by, mandated_at, updated_by',
            'update' => 'is_on, is_mandated, mandate_reason, mandated_by, mandated_at, updated_by, updated_at',
            'delete' => false,
        ],
        'notification_user_prefs' => [
            'insert' => 'id, tenant_id, user_id, family, channel, is_on',
            'update' => 'is_on, updated_at',
            'delete' => false,
        ],
        'notification_profiles' => [
            'insert' => 'id, tenant_id, user_id, phone, sms_opted_in_at, timezone_name, muted_until',
            'update' => 'phone, sms_opted_in_at, timezone_name, muted_until, updated_at',
            'delete' => false,
        ],
        'notification_deliveries' => [
            'insert' => 'id, tenant_id, user_id, category, family, channel, event_id, state, reason, payload',
            'update' => 'state, reason, sent_at',
            'delete' => false,
        ],
        'translation_overrides' => [
            'insert' => 'id, tenant_id, key, language_code, value, updated_by',
            'update' => 'value, updated_by, updated_at, version',
            'delete' => true,
        ],
        'translation_hits' => [
            'insert' => 'id, tenant_id, key, language_code, day, hits, misses, last_hit_at',
            'update' => 'hits, misses, last_hit_at',
            'delete' => true,
        ],
        'tenant_languages' => [
            'insert' => 'id, tenant_id, language_code, is_enabled, is_customer_enabled, changed_by',
            'update' => 'is_enabled, is_customer_enabled, changed_by, changed_at',
            'delete' => false,
        ],
        'theme_versions' => [
            'insert' => 'id, tenant_id, version, payload, kind, restored_version, changes, published_by',
            'update' => '',
            'delete' => false,
        ],
        'theme_drafts' => [
            'insert' => 'id, tenant_id, payload, base_version, revision, holder_id, holder_since, holder_seen_at, saved_by, saved_at',
            'update' => 'payload, base_version, revision, holder_id, holder_since, holder_seen_at, saved_by, saved_at',
            'delete' => true,
        ],
        'brand_assets' => [
            'insert' => 'id, tenant_id, kind, storage_path, original_name, mime, size_bytes, width, height, sha256, stripped, derivatives, uploaded_by',
            'update' => 'removed_at, derivatives',
            'delete' => false,
        ],
        'email_template_pins' => [
            'insert' => 'id, tenant_id, template_key, pinned_version, reason, pinned_by',
            'update' => 'released_at, released_by',
            'delete' => false,
        ],
        'sender_domains' => [
            'insert' => 'id, tenant_id, domain, state, spf_seen, dkim_seen, dmarc_seen, last_checked_at, verified_at, lapsed_at',
            'update' => 'state, spf_seen, dkim_seen, dmarc_seen, last_checked_at, verified_at, lapsed_at',
            'delete' => false,
        ],
        'pending_changes' => [
            'insert' => 'id, tenant_id, action, summary, payload, requested_by',
            'update' => 'state, decided_by, decided_at, outcome',
            'delete' => false,
        ],
        'config_transfers' => [
            'insert' => 'id, tenant_id, kind, file_name, source_name, platform_version, state, counts, actor_id',
            'update' => 'state, counts, started_at, finished_at',
            'delete' => false,
        ],
        'config_transfer_rows' => [
            'insert' => 'id, tenant_id, transfer_id, position, area, item_key, current_value, incoming_value, verdict, verdict_code, verdict_detail, is_selected',
            'update' => 'is_selected, outcome, error, audit_id, applied_at',
            'delete' => false,
        ],
    ];

    public function up(): void
    {
        DB::statement("SELECT set_config('app.tenant_id', '00000000-0000-0000-0000-000000000000', true)");

        DB::statement(<<<'SQL'
            CREATE TABLE tenant_feature_flags (
                id uuid PRIMARY KEY,
                tenant_id uuid NOT NULL REFERENCES tenants(id),
                feature_key text NOT NULL,
                is_on boolean NOT NULL,
                changed_by uuid REFERENCES users(id),
                changed_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                reason text,
                cascade_from text,
                created_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                CONSTRAINT tenant_feature_flags_one_row UNIQUE (tenant_id, feature_key)
            )
            SQL);

        DB::statement(<<<'SQL'
            CREATE TABLE parked_module_work (
                id uuid PRIMARY KEY,
                tenant_id uuid NOT NULL REFERENCES tenants(id),
                feature_key text NOT NULL,
                work_class text NOT NULL,
                event_id uuid NOT NULL,
                reference jsonb NOT NULL DEFAULT '{}'::jsonb,
                parked_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                released_at timestamptz(6),
                handed_out_at timestamptz(6),
                CONSTRAINT parked_module_work_once UNIQUE (tenant_id, work_class, event_id)
            )
            SQL);
        DB::statement('CREATE INDEX parked_module_work_waiting ON parked_module_work (tenant_id, feature_key, id) WHERE handed_out_at IS NULL');

        DB::statement(<<<'SQL'
            CREATE TABLE notification_role_defaults (
                id uuid PRIMARY KEY,
                tenant_id uuid NOT NULL REFERENCES tenants(id),
                role_id uuid NOT NULL REFERENCES roles(id),
                family text NOT NULL,
                channel text NOT NULL CHECK (channel IN ('in_app', 'email', 'sms')),
                is_on boolean,
                is_mandated boolean NOT NULL DEFAULT false,
                mandate_reason text,
                mandated_by uuid REFERENCES users(id),
                mandated_at timestamptz(6),
                updated_by uuid REFERENCES users(id),
                updated_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                CONSTRAINT notification_role_defaults_one_row UNIQUE (tenant_id, role_id, family, channel),
                CONSTRAINT notification_role_defaults_mandate_says_why CHECK (NOT is_mandated OR (mandate_reason IS NOT NULL AND length(btrim(mandate_reason)) > 0 AND mandated_at IS NOT NULL))
            )
            SQL);

        DB::statement(<<<'SQL'
            CREATE TABLE notification_user_prefs (
                id uuid PRIMARY KEY,
                tenant_id uuid NOT NULL REFERENCES tenants(id),
                user_id uuid NOT NULL REFERENCES users(id),
                family text NOT NULL,
                channel text NOT NULL CHECK (channel IN ('in_app', 'email', 'sms')),
                is_on boolean,
                updated_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                CONSTRAINT notification_user_prefs_one_row UNIQUE (tenant_id, user_id, family, channel)
            )
            SQL);

        // `phone` is ciphertext (the application's encrypter), never a readable number.
        DB::statement(<<<'SQL'
            CREATE TABLE notification_profiles (
                id uuid PRIMARY KEY,
                tenant_id uuid NOT NULL REFERENCES tenants(id),
                user_id uuid NOT NULL REFERENCES users(id),
                phone text,
                sms_opted_in_at timestamptz(6),
                timezone_name varchar(64) REFERENCES ref_timezones(code),
                muted_until timestamptz(6),
                updated_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                CONSTRAINT notification_profiles_one_row UNIQUE (tenant_id, user_id),
                CONSTRAINT notification_profiles_consent_needs_a_phone CHECK (sms_opted_in_at IS NULL OR phone IS NOT NULL)
            )
            SQL);

        DB::statement(<<<'SQL'
            CREATE TABLE notification_deliveries (
                id uuid PRIMARY KEY,
                tenant_id uuid NOT NULL REFERENCES tenants(id),
                user_id uuid NOT NULL REFERENCES users(id),
                category text NOT NULL,
                family text NOT NULL,
                channel text NOT NULL CHECK (channel IN ('email', 'sms')),
                event_id uuid NOT NULL,
                state text NOT NULL DEFAULT 'waiting' CHECK (state IN ('waiting', 'sent', 'failed', 'skipped')),
                reason text,
                payload jsonb NOT NULL DEFAULT '{}'::jsonb,
                created_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                sent_at timestamptz(6),
                CONSTRAINT notification_deliveries_once UNIQUE (tenant_id, user_id, category, channel, event_id)
            )
            SQL);

        DB::statement(<<<'SQL'
            CREATE TABLE translation_overrides (
                id uuid PRIMARY KEY,
                tenant_id uuid NOT NULL REFERENCES tenants(id),
                key text NOT NULL,
                language_code varchar(16) NOT NULL REFERENCES ref_languages(code),
                value text NOT NULL,
                updated_by uuid REFERENCES users(id),
                version integer NOT NULL DEFAULT 1,
                created_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                updated_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                CONSTRAINT translation_overrides_one_row UNIQUE (tenant_id, language_code, key)
            )
            SQL);

        DB::statement(<<<'SQL'
            CREATE TABLE translation_hits (
                id uuid PRIMARY KEY,
                tenant_id uuid NOT NULL REFERENCES tenants(id),
                key text NOT NULL,
                language_code varchar(16) NOT NULL,
                day date NOT NULL,
                hits integer NOT NULL DEFAULT 0,
                misses integer NOT NULL DEFAULT 0,
                last_hit_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                CONSTRAINT translation_hits_one_row UNIQUE (tenant_id, language_code, day, key)
            )
            SQL);

        DB::statement(<<<'SQL'
            CREATE TABLE tenant_languages (
                id uuid PRIMARY KEY,
                tenant_id uuid NOT NULL REFERENCES tenants(id),
                language_code varchar(16) NOT NULL REFERENCES ref_languages(code),
                is_enabled boolean NOT NULL,
                is_customer_enabled boolean NOT NULL,
                changed_by uuid REFERENCES users(id),
                changed_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                CONSTRAINT tenant_languages_one_row UNIQUE (tenant_id, language_code),
                CONSTRAINT tenant_languages_customers_need_it_on CHECK (is_enabled OR NOT is_customer_enabled),
                CONSTRAINT tenant_languages_english_stays CHECK (language_code <> 'en' OR (is_enabled AND is_customer_enabled))
            )
            SQL);

        DB::statement(<<<'SQL'
            CREATE TABLE theme_versions (
                id uuid PRIMARY KEY,
                tenant_id uuid NOT NULL REFERENCES tenants(id),
                version integer NOT NULL CHECK (version > 0),
                payload jsonb NOT NULL,
                kind text NOT NULL CHECK (kind IN ('seed', 'publish', 'rollback')),
                restored_version integer,
                changes jsonb NOT NULL DEFAULT '[]'::jsonb,
                published_by uuid REFERENCES users(id),
                published_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                CONSTRAINT theme_versions_one_row UNIQUE (tenant_id, version),
                CONSTRAINT theme_versions_rollback_names_its_source CHECK ((kind = 'rollback') = (restored_version IS NOT NULL)),
                CONSTRAINT theme_versions_only_the_seed_has_no_author CHECK (kind = 'seed' OR published_by IS NOT NULL)
            )
            SQL);

        DB::statement(<<<'SQL'
            CREATE TABLE theme_drafts (
                id uuid PRIMARY KEY,
                tenant_id uuid NOT NULL REFERENCES tenants(id),
                payload jsonb NOT NULL,
                base_version integer NOT NULL,
                revision integer NOT NULL DEFAULT 1,
                holder_id uuid REFERENCES users(id),
                holder_since timestamptz(6),
                holder_seen_at timestamptz(6),
                saved_by uuid REFERENCES users(id),
                saved_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                CONSTRAINT theme_drafts_at_most_one UNIQUE (tenant_id)
            )
            SQL);

        DB::statement(<<<'SQL'
            CREATE TABLE brand_assets (
                id uuid PRIMARY KEY,
                tenant_id uuid NOT NULL REFERENCES tenants(id),
                kind text NOT NULL CHECK (kind IN ('logo_light', 'logo_dark', 'favicon', 'login_background', 'staff_picture')),
                storage_path text NOT NULL,
                original_name text NOT NULL,
                mime text NOT NULL CHECK (mime IN ('image/svg+xml', 'image/png', 'image/jpeg', 'image/webp')),
                size_bytes integer NOT NULL CHECK (size_bytes > 0),
                width integer,
                height integer,
                sha256 char(64) NOT NULL,
                stripped jsonb NOT NULL DEFAULT '[]'::jsonb,
                derivatives jsonb NOT NULL DEFAULT '{}'::jsonb,
                uploaded_by uuid REFERENCES users(id),
                created_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                removed_at timestamptz(6)
            )
            SQL);
        DB::statement('CREATE INDEX brand_assets_by_kind ON brand_assets (tenant_id, kind, id)');

        DB::statement(<<<'SQL'
            CREATE TABLE email_template_pins (
                id uuid PRIMARY KEY,
                tenant_id uuid NOT NULL REFERENCES tenants(id),
                template_key text NOT NULL,
                pinned_version integer NOT NULL,
                reason text,
                pinned_by uuid NOT NULL REFERENCES users(id),
                pinned_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                released_at timestamptz(6),
                released_by uuid REFERENCES users(id)
            )
            SQL);
        DB::statement('CREATE UNIQUE INDEX email_template_pins_one_live ON email_template_pins (tenant_id, template_key) WHERE released_at IS NULL');

        DB::statement(<<<'SQL'
            CREATE TABLE sender_domains (
                id uuid PRIMARY KEY,
                tenant_id uuid NOT NULL REFERENCES tenants(id),
                domain text NOT NULL,
                state text NOT NULL DEFAULT 'waiting' CHECK (state IN ('waiting', 'verified', 'lapsed')),
                spf_seen boolean NOT NULL DEFAULT false,
                dkim_seen boolean NOT NULL DEFAULT false,
                dmarc_seen boolean NOT NULL DEFAULT false,
                first_seen_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                last_checked_at timestamptz(6),
                verified_at timestamptz(6),
                lapsed_at timestamptz(6),
                CONSTRAINT sender_domains_one_row UNIQUE (tenant_id, domain),
                CONSTRAINT sender_domains_verified_is_observed CHECK (state <> 'verified' OR (spf_seen AND dkim_seen AND dmarc_seen AND verified_at IS NOT NULL))
            )
            SQL);

        DB::statement(<<<'SQL'
            CREATE TABLE pending_changes (
                id uuid PRIMARY KEY,
                tenant_id uuid NOT NULL REFERENCES tenants(id),
                action text NOT NULL,
                summary jsonb NOT NULL DEFAULT '{}'::jsonb,
                payload jsonb NOT NULL,
                state text NOT NULL DEFAULT 'waiting' CHECK (state IN ('waiting', 'approved', 'rejected', 'withdrawn')),
                requested_by uuid NOT NULL REFERENCES users(id),
                requested_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                decided_by uuid REFERENCES users(id),
                decided_at timestamptz(6),
                outcome jsonb,
                CONSTRAINT pending_changes_needs_a_second_person CHECK (state NOT IN ('approved', 'rejected') OR (decided_by IS NOT NULL AND decided_by <> requested_by))
            )
            SQL);
        DB::statement("CREATE INDEX pending_changes_waiting ON pending_changes (tenant_id, action, id) WHERE state = 'waiting'");

        DB::statement(<<<'SQL'
            CREATE TABLE config_transfers (
                id uuid PRIMARY KEY,
                tenant_id uuid NOT NULL REFERENCES tenants(id),
                kind text NOT NULL CHECK (kind IN ('export', 'import')),
                file_name text NOT NULL,
                source_name text,
                platform_version text NOT NULL,
                state text NOT NULL CHECK (state IN ('downloaded', 'reviewing', 'running', 'stopped', 'finished', 'discarded')),
                counts jsonb NOT NULL DEFAULT '{}'::jsonb,
                actor_id uuid NOT NULL REFERENCES users(id),
                created_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                started_at timestamptz(6),
                finished_at timestamptz(6)
            )
            SQL);
        DB::statement('CREATE INDEX config_transfers_recent ON config_transfers (tenant_id, id DESC)');

        DB::statement(<<<'SQL'
            CREATE TABLE config_transfer_rows (
                id uuid PRIMARY KEY,
                tenant_id uuid NOT NULL REFERENCES tenants(id),
                transfer_id uuid NOT NULL REFERENCES config_transfers(id),
                position integer NOT NULL,
                area text NOT NULL,
                item_key text NOT NULL,
                current_value jsonb,
                incoming_value jsonb,
                verdict text NOT NULL CHECK (verdict IN ('ready', 'look', 'same', 'blocked')),
                verdict_code text,
                verdict_detail jsonb NOT NULL DEFAULT '{}'::jsonb,
                is_selected boolean NOT NULL DEFAULT false,
                outcome text CHECK (outcome IN ('applied', 'failed')),
                error text,
                audit_id uuid,
                applied_at timestamptz(6),
                CONSTRAINT config_transfer_rows_order UNIQUE (tenant_id, transfer_id, position),
                CONSTRAINT config_transfer_rows_blocked_never_ticked CHECK (verdict NOT IN ('blocked', 'same') OR NOT is_selected)
            )
            SQL);

        foreach (self::GRANTS as $table => $grant) {
            DB::statement("ALTER TABLE {$table} ENABLE ROW LEVEL SECURITY");
            DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
            DB::statement(<<<SQL
                CREATE POLICY tenant_isolation ON {$table}
                    USING (tenant_id = current_setting('app.tenant_id')::uuid)
                    WITH CHECK (tenant_id = current_setting('app.tenant_id')::uuid)
                SQL);
            DB::statement("REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON {$table} FROM app");
            DB::statement("GRANT INSERT ({$grant['insert']}) ON {$table} TO app");
            if ($grant['update'] !== '') {
                DB::statement("GRANT UPDATE ({$grant['update']}) ON {$table} TO app");
            }
            if ($grant['delete']) {
                DB::statement("GRANT DELETE ON {$table} TO app");
            }
        }
    }

    public function down(): void
    {
        foreach (array_reverse(array_keys(self::GRANTS)) as $table) {
            DB::statement("DROP TABLE IF EXISTS {$table}");
        }
    }
};
