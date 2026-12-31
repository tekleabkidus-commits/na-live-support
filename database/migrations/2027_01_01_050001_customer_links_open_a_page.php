<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A link we send to a customer opens a page (Doc 14 FR-04 / SEC-05, Doc 10 FR-16; ADR 0086).
 *
 *  - `resolve_kb_article_tenant(uuid)`: which company an article belongs to, asked before any company is bound.
 *    One id in, one id out, the same shape as resolve_tenant_state(); everything after it runs under RLS.
 *  - `sms_template_versions.link_article_id`: the article that {{link}} in this version points to. On the VERSION,
 *    because a version never changes: a rollback and a pinned broadcast bring their own link.
 *  - `sms_messages.skip_reason` may say `broadcast_canceled` (Doc 14 FR-17: "cancel stops un-sent remainder").
 */
return new class extends Migration
{
    private const REASONS = "'feature_disabled','hold_all_sends','no_gateway','no_phone','opted_out','blocked','rg_flagged','marketing_suppressed','duplicate','quiet_hours','unknown_template_ref','render_missing_variable','no_route','broadcast_canceled'";

    public function up(): void
    {
        DB::unprepared('DROP FUNCTION IF EXISTS resolve_kb_article_tenant(uuid);');
        DB::unprepared(<<<'SQL'
            CREATE FUNCTION resolve_kb_article_tenant(p_article_id uuid)
            RETURNS uuid
            LANGUAGE sql
            STABLE
            SECURITY DEFINER
            SET search_path = public, pg_temp
            AS $$
                SELECT a.tenant_id FROM kb_articles a WHERE a.id = p_article_id;
            $$;
        SQL);
        DB::statement('ALTER FUNCTION resolve_kb_article_tenant(uuid) OWNER TO key_resolver');
        DB::statement('REVOKE ALL ON FUNCTION resolve_kb_article_tenant(uuid) FROM PUBLIC');
        DB::statement('GRANT EXECUTE ON FUNCTION resolve_kb_article_tenant(uuid) TO app');
        DB::statement('GRANT SELECT (id, tenant_id) ON kb_articles TO key_resolver');

        DB::statement('ALTER TABLE sms_template_versions ADD COLUMN link_article_id uuid REFERENCES kb_articles (id)');
        DB::statement('GRANT INSERT (link_article_id) ON sms_template_versions TO app');

        DB::statement('ALTER TABLE sms_messages DROP CONSTRAINT sms_messages_skip_reason_check');
        DB::statement('ALTER TABLE sms_messages ADD CONSTRAINT sms_messages_skip_reason_check CHECK (skip_reason IS NULL OR skip_reason IN ('.self::REASONS.')) NOT VALID');
        DB::statement('ALTER TABLE sms_messages VALIDATE CONSTRAINT sms_messages_skip_reason_check');
    }

    public function down(): void
    {
        // The wider list of reasons stays: rows may already carry the new one.
        DB::statement('ALTER TABLE sms_template_versions DROP COLUMN IF EXISTS link_article_id');
        DB::unprepared('DROP FUNCTION IF EXISTS resolve_kb_article_tenant(uuid);');
        DB::statement('REVOKE SELECT (id, tenant_id) ON kb_articles FROM key_resolver');
    }
};
