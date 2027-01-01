<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Doc 16 FR-01: two narrow doors for pages that are drawn before a company is known.
 *
 * - `resolve_brand_asset`: a picture of a published or drafted look by its own id. The address of a
 *   logo stands in emails, on the sign-in page and on websites, so it is asked for by strangers. It
 *   answers with where the file lies and nothing about the company. Who may guess the address of a
 *   random UUIDv7 gets a logo.
 * - `sole_active_tenant`: on an installation with one company the sign-in page is that company's,
 *   also for a browser that was never here. With two it answers nothing, and tells nobody how many.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->down(); // `migrate:fresh` drops tables and leaves functions

        DB::unprepared(<<<'SQL'
            CREATE FUNCTION resolve_brand_asset(p_id uuid)
            RETURNS TABLE (storage_path text, mime text, derivatives jsonb)
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp
            AS $$ SELECT b.storage_path, b.mime, b.derivatives FROM brand_assets b WHERE b.id = p_id AND b.removed_at IS NULL $$;

            CREATE FUNCTION sole_active_tenant()
            RETURNS uuid
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = public, pg_temp
            AS $$ SELECT (array_agg(t.id))[1] FROM tenants t WHERE t.state = 'active' HAVING count(*) = 1 $$;
        SQL);

        DB::statement('GRANT SELECT ON brand_assets TO key_resolver');
        foreach (['resolve_brand_asset(uuid)', 'sole_active_tenant()'] as $function) {
            DB::statement("ALTER FUNCTION {$function} OWNER TO key_resolver");
            DB::statement("REVOKE ALL ON FUNCTION {$function} FROM PUBLIC");
            DB::statement("GRANT EXECUTE ON FUNCTION {$function} TO app");
        }
    }

    public function down(): void
    {
        DB::unprepared('DROP FUNCTION IF EXISTS resolve_brand_asset(uuid); DROP FUNCTION IF EXISTS sole_active_tenant();');
    }
};
