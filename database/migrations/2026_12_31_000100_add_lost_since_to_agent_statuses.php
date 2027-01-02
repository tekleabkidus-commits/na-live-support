<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Since when an agent is lost whom a supervisor has set to Away or Offline (Doc 11 FR-16a).
 *
 * The supervisor's status overwrites the row, and with it the moment of the loss. Database time (C-11).
 * Add-only and nullable (C-12): empty says "was not lost".
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SELECT set_config('app.tenant_id', '00000000-0000-0000-0000-000000000000', true)");

        Schema::table('agent_statuses', function (Blueprint $table): void {
            $table->timestampTz('lost_since', 6)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('agent_statuses', function (Blueprint $table): void {
            $table->dropColumn('lost_since');
        });
    }
};
