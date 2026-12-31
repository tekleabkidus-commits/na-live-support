<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The files an agent has added to a reply (Doc 07 FR-18, Doc 04 T-04, ADR 0083).
 *
 * A row exists only after the virus scan said "clean", so a row IS the proof of the scan: there is no
 * column for another answer. `used_at`: a message carries the file, and its object belongs to that message.
 * `removed_at`: the agent took it away, or nobody sent it in time; the object is gone and the name with it.
 * No DELETE for the app role (ADR 0003). `created_at` is the database's own time (C-11).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SELECT set_config('app.tenant_id', '00000000-0000-0000-0000-000000000000', true)");

        Schema::create('message_uploads', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('conversation_id');
            $table->uuid('user_id');
            $table->string('client_key', 64); // the page's own key: a repeated upload is one file
            $table->string('storage_key', 255);
            $table->string('kind', 16);
            $table->string('mime', 127);
            $table->bigInteger('bytes');
            $table->integer('width')->nullable();
            $table->integer('height')->nullable();
            $table->string('file_name', 200);
            $table->timestampTz('used_at', 6)->nullable();
            $table->timestampTz('removed_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->default(DB::raw('clock_timestamp()'));

            $table->foreign('tenant_id')->references('id')->on('tenants');
            $table->foreign('conversation_id')->references('id')->on('conversations');
            $table->foreign('user_id')->references('id')->on('users');
        });

        DB::statement("ALTER TABLE message_uploads ADD CONSTRAINT message_uploads_kind_check CHECK (kind IN ('photo', 'video', 'voice', 'audio', 'document'))");
        DB::statement('ALTER TABLE message_uploads ADD CONSTRAINT message_uploads_bytes_check CHECK (bytes > 0)');
        DB::statement('CREATE UNIQUE INDEX message_uploads_client_key_unique ON message_uploads (tenant_id, user_id, conversation_id, client_key)');
        // The two questions asked of it: what waits in this reply box, and what waited too long.
        DB::statement('CREATE INDEX message_uploads_unsent_index ON message_uploads (tenant_id, created_at) WHERE used_at IS NULL AND removed_at IS NULL');

        DB::statement('REVOKE INSERT, UPDATE, DELETE ON message_uploads FROM app');
        DB::statement('GRANT INSERT (id, tenant_id, conversation_id, user_id, client_key, storage_key, kind, mime, bytes, width, height, file_name) ON message_uploads TO app');
        DB::statement('GRANT UPDATE (used_at, removed_at, file_name) ON message_uploads TO app');

        DB::statement('ALTER TABLE message_uploads ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE message_uploads FORCE ROW LEVEL SECURITY');
        DB::statement(<<<'SQL'
            CREATE POLICY tenant_isolation ON message_uploads
                USING (tenant_id = current_setting('app.tenant_id')::uuid)
                WITH CHECK (tenant_id = current_setting('app.tenant_id')::uuid)
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('message_uploads');
    }
};
