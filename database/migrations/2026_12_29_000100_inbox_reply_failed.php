<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `ticket_list_items.reply_failed` — Doc 07 FR-09's row says that a staff reply did not go out
 * (ruling of 2026-12-29). Additive, with a default, so code from before it keeps working. Like
 * `older_channel_activity`: a derived boolean the projector recomputes from the messages, no
 * ordering key and no timestamp (R-19b), written by the app role — hence its two column grants.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE ticket_list_items ADD COLUMN reply_failed boolean NOT NULL DEFAULT false');
        DB::statement('GRANT INSERT (reply_failed), UPDATE (reply_failed) ON ticket_list_items TO app');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE ticket_list_items DROP COLUMN reply_failed');
    }
};
