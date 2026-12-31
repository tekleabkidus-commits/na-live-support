<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Doc 16 FR-07 (B6-S14 N09, N10): the third language on the reference list.
 *
 * It arrives switched off everywhere and with no shipped texts. The language page shows
 * that number (0 percent) before anyone switches it on, a missing text falls back to
 * English (C-08), and customers get it only when the company's own texts are complete.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('ref_languages')->insertOrIgnore([
            'id' => (string) Str::uuid7(),
            'code' => 'om',
            'name_i18n_key' => 'ref.language.om',
            'direction' => 'ltr',
            'created_at' => DB::raw('now()'),
            'updated_at' => DB::raw('now()'),
        ]);
    }

    public function down(): void
    {
        DB::table('ref_languages')->where('code', 'om')->delete();
    }
};
