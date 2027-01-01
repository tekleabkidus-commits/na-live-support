<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * What Telegram has shown us about the length of the reply window (Doc 05 FR-21, BR-05, EC-14; frame D02).
 *
 * One row for each reply that Telegram refused although our own window was still open: how long the setting
 * said, and how long the window can have been at most. A line is the ACCOUNT on a bot and not the connection
 * id, which is new after every reconnect (AccountLines).
 *
 * Insert-only. `created_at` orders the record, so the app role cannot name it. One row per message: the
 * same refusal delivered twice is one observation (C-09).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SELECT set_config('app.tenant_id', '00000000-0000-0000-0000-000000000000', true)");

        DB::statement(<<<'SQL'
            CREATE TABLE telegram_window_observations (
                id               uuid           NOT NULL PRIMARY KEY,
                tenant_id        uuid           NOT NULL REFERENCES tenants (id),
                bot_id           uuid           NOT NULL REFERENCES telegram_bots (id),
                account_user_id  bigint         NOT NULL,
                message_id       uuid           NOT NULL,
                configured_hours integer        NOT NULL,
                observed_seconds integer        NOT NULL,
                created_at       timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                CONSTRAINT telegram_window_observations_seconds_check CHECK (observed_seconds >= 0),
                CONSTRAINT telegram_window_observations_message_unique UNIQUE (tenant_id, message_id)
            )
        SQL);
        DB::statement('CREATE INDEX telegram_window_observations_line ON telegram_window_observations (tenant_id, bot_id, account_user_id, observed_seconds)');

        DB::statement('ALTER TABLE telegram_window_observations ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE telegram_window_observations FORCE ROW LEVEL SECURITY');
        DB::statement(<<<'SQL'
            CREATE POLICY tenant_isolation ON telegram_window_observations
                USING (tenant_id = current_setting('app.tenant_id')::uuid)
                WITH CHECK (tenant_id = current_setting('app.tenant_id')::uuid)
        SQL);

        DB::statement('REVOKE INSERT, UPDATE, DELETE ON telegram_window_observations FROM app');
        DB::statement('GRANT SELECT ON telegram_window_observations TO app');
        DB::statement('GRANT INSERT (id, tenant_id, bot_id, account_user_id, message_id, configured_hours, observed_seconds) ON telegram_window_observations TO app');
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS telegram_window_observations');
    }
};
