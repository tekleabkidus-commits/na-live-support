<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When we received the update that gave a connection its state (Doc 05 FR-09).
 *
 * The first inbound step is now tried again after a pause, and a parked update can be re-driven
 * days later. Without this an old "paused" could land after a newer "active" and undo it — and
 * the state decides whether customer messages are taken in.
 *
 * A propagated DB-time reading (the webhook asks the database, C-11), like last_inbound_at: the
 * app writes it, never from its own clock. Add-only and nullable: old rows accept the next update.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SELECT set_config('app.tenant_id', '00000000-0000-0000-0000-000000000000', true)");

        Schema::table('telegram_business_connections', function (Blueprint $table): void {
            $table->timestampTz('update_received_at', 6)->nullable();
        });

        DB::statement('GRANT INSERT (update_received_at), UPDATE (update_received_at) ON telegram_business_connections TO app');
    }

    public function down(): void
    {
        Schema::table('telegram_business_connections', function (Blueprint $table): void {
            $table->dropColumn('update_received_at');
        });
    }
};
