<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Doc 16: what has to be remembered so that order and ownership hold.
 *
 *  - `early_message_deletions` (EC-06): a customer deleted a message that this platform has not
 *    saved yet, because it waits behind a switch or in a queue. The deletion is kept until the
 *    message is there. It holds numbers of the channel and never a word of the message.
 *  - `sender_domains.proof` (SEC-03): a value that only this company was told to put into its DNS,
 *    so an address can be used by the company that owns the domain and by nobody else. One domain
 *    is verified for one company.
 *  - `parked_module_work`: an index for the question "does anything wait?", which is asked before
 *    every piece of work, and a way to remove what was handed out long ago. What still waits
 *    cannot be removed: the policy says so and not only the code (BR-04).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SELECT set_config('app.tenant_id', '00000000-0000-0000-0000-000000000000', true)");

        DB::statement(<<<'SQL'
            CREATE TABLE early_message_deletions (
                id uuid PRIMARY KEY,
                tenant_id uuid NOT NULL REFERENCES tenants(id),
                channel text NOT NULL,
                channel_ref_id text NOT NULL,
                external_chat_id text NOT NULL,
                external_message_id text NOT NULL,
                connection_id text NOT NULL,
                noted_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                CONSTRAINT early_message_deletions_once UNIQUE (tenant_id, channel, channel_ref_id, external_chat_id, external_message_id, connection_id)
            )
            SQL);
        DB::statement('CREATE INDEX early_message_deletions_age ON early_message_deletions (tenant_id, noted_at)');
        DB::statement('ALTER TABLE early_message_deletions ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE early_message_deletions FORCE ROW LEVEL SECURITY');
        DB::statement(<<<'SQL'
            CREATE POLICY tenant_isolation ON early_message_deletions
                USING (tenant_id = current_setting('app.tenant_id')::uuid)
                WITH CHECK (tenant_id = current_setting('app.tenant_id')::uuid)
            SQL);
        DB::statement('REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON early_message_deletions FROM app');
        DB::statement('GRANT INSERT (id, tenant_id, channel, channel_ref_id, external_chat_id, external_message_id, connection_id), DELETE ON early_message_deletions TO app');

        DB::statement('ALTER TABLE sender_domains ADD COLUMN proof text, ADD COLUMN owner_seen boolean NOT NULL DEFAULT false, ADD COLUMN held_elsewhere boolean NOT NULL DEFAULT false');
        DB::statement("UPDATE sender_domains SET state = 'waiting' WHERE state = 'verified'"); // nobody has shown yet whose domain it is
        DB::statement("ALTER TABLE sender_domains ADD CONSTRAINT sender_domains_verified_has_its_owner CHECK (state <> 'verified' OR (owner_seen AND proof IS NOT NULL AND NOT held_elsewhere))");
        DB::statement("CREATE UNIQUE INDEX sender_domains_one_owner ON sender_domains (domain) WHERE state = 'verified'");
        DB::statement('GRANT INSERT (proof), UPDATE (proof, owner_seen, held_elsewhere) ON sender_domains TO app');

        DB::statement('CREATE INDEX parked_module_work_unreleased ON parked_module_work (tenant_id, feature_key) WHERE released_at IS NULL');
        DB::statement('CREATE INDEX parked_module_work_done ON parked_module_work (tenant_id, handed_out_at) WHERE handed_out_at IS NOT NULL');
        DB::statement('CREATE POLICY only_what_was_handed_out ON parked_module_work AS RESTRICTIVE FOR DELETE USING (handed_out_at IS NOT NULL)');
        DB::statement('GRANT DELETE ON parked_module_work TO app');
    }

    public function down(): void
    {
        DB::statement('REVOKE DELETE ON parked_module_work FROM app');
        DB::statement('DROP POLICY IF EXISTS only_what_was_handed_out ON parked_module_work');
        DB::statement('DROP INDEX IF EXISTS parked_module_work_done');
        DB::statement('DROP INDEX IF EXISTS parked_module_work_unreleased');
        DB::statement('DROP INDEX IF EXISTS sender_domains_one_owner');
        DB::statement('ALTER TABLE sender_domains DROP CONSTRAINT IF EXISTS sender_domains_verified_has_its_owner, DROP COLUMN IF EXISTS held_elsewhere, DROP COLUMN IF EXISTS owner_seen, DROP COLUMN IF EXISTS proof');
        DB::statement('DROP TABLE IF EXISTS early_message_deletions');
    }
};
