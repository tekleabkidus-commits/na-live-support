<?php

declare(strict_types=1);

use App\Domain\Conversations\Storage\MessagePartitions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The files that are not at their end yet (Doc 04 FR-10 step 5), for conversations:media-sweep: a partial index
 * that stays as small as the number of those files.
 *
 * `messages` is a HOT table (ci/migration-safety.php) and partitioned. Postgres builds an index CONCURRENTLY only on
 * one partition, so each one gets its own and is then attached to the parent's; a new month inherits it. A run
 * that was cut leaves an index that is not valid: it is taken away and built again.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const NAME = 'messages_media_open_index';

    private const ON = <<<'SQL'
        (tenant_id, created_at)
         WHERE NOT quarantined AND (media @> '[{"scan_status": "pending"}]'::jsonb OR media @> '[{"scan_status": "scanning"}]'::jsonb)
        SQL;

    public function up(): void
    {
        DB::statement('CREATE INDEX IF NOT EXISTS '.self::NAME.' ON ONLY messages '.self::ON);

        foreach ([...app(MessagePartitions::class)->existing(), 'messages_default'] as $partition) {
            $index = $partition.'_media_open_index';
            if (DB::selectOne('SELECT 1 FROM pg_inherits h JOIN pg_index x ON x.indexrelid = h.inhrelid WHERE h.inhparent = to_regclass(?) AND x.indrelid = to_regclass(?)', [self::NAME, $partition]) !== null) {
                continue; // it has one: attached by an earlier run, or inherited when the month was made
            }
            DB::statement("DROP INDEX CONCURRENTLY IF EXISTS {$index}");
            DB::statement("CREATE INDEX CONCURRENTLY {$index} ON {$partition} ".self::ON);
            DB::statement('ALTER INDEX '.self::NAME." ATTACH PARTITION {$index}");
        }
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS '.self::NAME);
    }
};
