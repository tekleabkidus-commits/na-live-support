<?php

declare(strict_types=1);

use App\Support\Events\EventPartitions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Doc 15 — what the reports need from tables of other documents (expand only, nothing changes for their owners):
 *
 *   events                  an index on "which ticket", so one ticket's history is found without reading a month;
 *                           and one on "which chat" for the article events (deflection, Doc 10 FR-12)
 *   widget_health_counters  how often a proactive invitation was shown and taken (Doc 13 SS-02, R-04)
 *
 * `events` is partitioned: each partition gets its index CONCURRENTLY and is attached, as in
 * 2026_12_31_000100_messages_media_open_index. A new month inherits it.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const INDEXES = [
        'events_ticket_history' => "(tenant_id, coalesce(payload->>'ticket_id', payload->>'source_ticket_id'), occurred_at) WHERE coalesce(payload->>'ticket_id', payload->>'source_ticket_id') IS NOT NULL",
        'events_article_chat' => "(tenant_id, (payload->>'conversation_id'), occurred_at) WHERE name IN ('kb.article.viewed', 'kb.article.cited_by_ai')",
    ];

    public function up(): void
    {
        DB::statement('ALTER TABLE widget_health_counters ADD COLUMN IF NOT EXISTS proactive_shown bigint NOT NULL DEFAULT 0');
        DB::statement('ALTER TABLE widget_health_counters ADD COLUMN IF NOT EXISTS proactive_accepted bigint NOT NULL DEFAULT 0');
        DB::statement('GRANT INSERT (proactive_shown, proactive_accepted), UPDATE (proactive_shown, proactive_accepted) ON widget_health_counters TO app');

        foreach (self::INDEXES as $name => $on) {
            DB::statement("CREATE INDEX IF NOT EXISTS {$name} ON ONLY events {$on}");
            foreach ([...app(EventPartitions::class)->existing(), 'events_default'] as $partition) {
                $index = $partition.str_replace('events', '', $name);
                if (DB::selectOne('SELECT 1 FROM pg_inherits h JOIN pg_index x ON x.indexrelid = h.inhrelid WHERE h.inhparent = to_regclass(?) AND x.indrelid = to_regclass(?)', [$name, $partition]) !== null) {
                    continue;
                }
                DB::statement("DROP INDEX CONCURRENTLY IF EXISTS {$index}");
                DB::statement("CREATE INDEX CONCURRENTLY {$index} ON {$partition} {$on}");
                DB::statement("ALTER INDEX {$name} ATTACH PARTITION {$index}");
            }
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::INDEXES) as $name) {
            DB::statement("DROP INDEX IF EXISTS {$name}");
        }
        DB::statement('ALTER TABLE widget_health_counters DROP COLUMN IF EXISTS proactive_shown');
        DB::statement('ALTER TABLE widget_health_counters DROP COLUMN IF EXISTS proactive_accepted');
    }
};
