<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The name an operator gives a published menu, "Ramadan promo" (Doc 05 FR-27; frame E05 draws it in the
 * version history). Add-only and nullable: a version from before it simply has no name. The store stays
 * insert-only, so the app role may write the column at INSERT and never again.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE telegram_menu_versions ADD COLUMN note text');
        DB::statement('GRANT INSERT (note) ON telegram_menu_versions TO app');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE telegram_menu_versions DROP COLUMN note');
    }
};
