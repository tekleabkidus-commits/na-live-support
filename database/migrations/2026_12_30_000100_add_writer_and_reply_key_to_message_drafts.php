<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What a saved reply draft says about itself (Doc 07 FR-22, Doc 04 FR-20).
 *
 * `writer` + `writer_seq`: which page saved it, and as its how-manieth save. Two saves of one page
 * can arrive in the wrong order; the page counts them, no clock is compared (C-11).
 * `reply_key`: the draft was typed on below a reply that was on its way, and begins with it. When
 * that reply lands, its words leave the draft.
 *
 * Add-only and nullable: a draft without them is saved and cleared as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SELECT set_config('app.tenant_id', '00000000-0000-0000-0000-000000000000', true)");

        Schema::table('message_drafts', function (Blueprint $table): void {
            $table->string('writer', 64)->nullable();
            $table->bigInteger('writer_seq')->nullable();
            $table->string('reply_key', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('message_drafts', function (Blueprint $table): void {
            $table->dropColumn(['writer', 'writer_seq', 'reply_key']);
        });
    }
};
