<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The picture a colleague shows beside their name (R-D10-2: this document keeps it). One row for each
 * person who has one; the file itself is a brand_assets row, so it is checked, scanned and stored
 * like every other picture. It is seen by colleagues only: the public door for logos leaves it out.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SELECT set_config('app.tenant_id', '00000000-0000-0000-0000-000000000000', true)");
        DB::statement(<<<'SQL'
            CREATE TABLE staff_pictures (
                id uuid PRIMARY KEY,
                tenant_id uuid NOT NULL REFERENCES tenants(id),
                user_id uuid NOT NULL REFERENCES users(id),
                asset_id uuid NOT NULL REFERENCES brand_assets(id),
                updated_at timestamptz(6) NOT NULL DEFAULT clock_timestamp(),
                CONSTRAINT staff_pictures_one_each UNIQUE (tenant_id, user_id)
            )
            SQL);
        DB::statement('ALTER TABLE staff_pictures ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE staff_pictures FORCE ROW LEVEL SECURITY');
        DB::statement(<<<'SQL'
            CREATE POLICY tenant_isolation ON staff_pictures
                USING (tenant_id = current_setting('app.tenant_id')::uuid)
                WITH CHECK (tenant_id = current_setting('app.tenant_id')::uuid)
            SQL);
        DB::statement('REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON staff_pictures FROM app');
        DB::statement('GRANT INSERT (id, tenant_id, user_id, asset_id) ON staff_pictures TO app');
        DB::statement('GRANT UPDATE (asset_id, updated_at) ON staff_pictures TO app');
        DB::statement('GRANT DELETE ON staff_pictures TO app');

        // Logos and backgrounds are for everybody who sees a mail or a website. A face is not.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION resolve_brand_asset(p_id uuid)
            RETURNS TABLE (storage_path text, mime text, derivatives jsonb)
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp
            AS $$ SELECT b.storage_path, b.mime, b.derivatives FROM brand_assets b WHERE b.id = p_id AND b.removed_at IS NULL AND b.kind <> 'staff_picture' $$;
        SQL);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS staff_pictures');
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION resolve_brand_asset(p_id uuid)
            RETURNS TABLE (storage_path text, mime text, derivatives jsonb)
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp
            AS $$ SELECT b.storage_path, b.mime, b.derivatives FROM brand_assets b WHERE b.id = p_id AND b.removed_at IS NULL $$;
        SQL);
    }
};
