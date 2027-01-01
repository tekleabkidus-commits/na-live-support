<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Doc 12 SEC-02 (ADR 0091): every webhook destination signs with a secret of its own, and can be removed.
 *
 * `secret_ref` / `previous_secret_ref` are vault references (C-13), never a value; `secret_rotated_at` opens the
 * hours in which the old secret still signs as well. A destination from before has no reference: it goes on
 * signing with `tenant.outbound_webhook_secret`.
 * `deleted_at`: removed is a mark, not a DELETE, because the deliveries stay as a record. The address of a
 * removed destination may be added again, so the unique index covers the living rows only.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE automation_webhook_destinations
                ADD COLUMN secret_ref          text,
                ADD COLUMN previous_secret_ref text,
                ADD COLUMN secret_rotated_at   timestamptz(6),
                ADD COLUMN deleted_at          timestamptz(6),
                ADD CONSTRAINT automation_webhook_destinations_secret_ref_check
                    CHECK (secret_ref IS NULL OR secret_ref ~ '^vault://webhook/'),
                ADD CONSTRAINT automation_webhook_destinations_previous_ref_check
                    CHECK (previous_secret_ref IS NULL OR previous_secret_ref ~ '^vault://webhook/')
        SQL);
        DB::statement('GRANT INSERT (secret_ref) ON automation_webhook_destinations TO app');
        DB::statement('GRANT UPDATE (secret_ref, previous_secret_ref, secret_rotated_at, deleted_at) ON automation_webhook_destinations TO app');

        DB::statement('CREATE UNIQUE INDEX automation_webhook_destinations_live_url ON automation_webhook_destinations (tenant_id, url) WHERE deleted_at IS NULL');
        DB::statement('DROP INDEX automation_webhook_destinations_url');
        // The log of one destination, newest first (C-05).
        DB::statement('CREATE INDEX automation_webhook_deliveries_log ON automation_webhook_deliveries (tenant_id, destination_id, id DESC)');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX automation_webhook_deliveries_log');
        DB::statement('CREATE UNIQUE INDEX automation_webhook_destinations_url ON automation_webhook_destinations (tenant_id, url)');
        DB::statement('DROP INDEX automation_webhook_destinations_live_url');
        DB::statement(<<<'SQL'
            ALTER TABLE automation_webhook_destinations
                DROP COLUMN secret_ref, DROP COLUMN previous_secret_ref, DROP COLUMN secret_rotated_at, DROP COLUMN deleted_at
        SQL);
    }
};
