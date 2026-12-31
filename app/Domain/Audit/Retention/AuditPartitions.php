<?php

declare(strict_types=1);

namespace App\Domain\Audit\Retention;

use App\Support\Tenancy\PlatformActor;
use App\Support\Tenancy\PlatformConnection;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The monthly partitions of the audit log and of its chain (Doc 17 T-01, FS-05).
 *
 * Six months ahead, twice the margin of the other tables: here a write that finds no partition
 * would be an integrity event. The bounds come from the catalogue, not from the names, because
 * the first partition holds everything from before Doc 17.
 */
final class AuditPartitions
{
    public const MONTHS_AHEAD = 6;

    public const TABLES = ['audit_log', 'audit_chain'];

    private const OWNER = 'pgsql_migrator';

    /** @return list<string> what was created */
    public function ensureFutureMonths(CarbonImmutable $today): array
    {
        $created = [];
        foreach (self::TABLES as $table) {
            $ends = array_column($this->existing($table), 'to');
            for ($i = 0; $i <= self::MONTHS_AHEAD; $i++) {
                $month = $today->utc()->startOfMonth()->addMonths($i);
                if (array_filter($ends, static fn (string $end): bool => $end > $month->toDateString()) !== []) {
                    continue;
                }
                $name = $table.'_'.$month->format('Y_m');
                $this->create($table, $name, $month);
                $ends[] = $month->addMonth()->toDateString();
                $created[] = $name;
            }
        }

        return $created;
    }

    public function create(string $table, string $name, CarbonImmutable $month): void
    {
        $db = DB::connection(self::OWNER);
        $db->transaction(function () use ($db, $table, $name, $month): void {
            $db->statement(sprintf("CREATE TABLE %s PARTITION OF %s FOR VALUES FROM ('%s') TO ('%s')", $name, $table, $this->bound($table, $month), $this->bound($table, $month->addMonth())));
            self::protect($name);
        });
    }

    /** The same rules the migration gives: row-level security of its own, and no write right (N-13). */
    public static function protect(string $partition): void
    {
        $db = DB::connection(self::OWNER);
        $db->statement("ALTER TABLE {$partition} ENABLE ROW LEVEL SECURITY");
        $db->statement("ALTER TABLE {$partition} FORCE ROW LEVEL SECURITY");
        $db->statement("CREATE POLICY tenant_isolation ON {$partition} USING (tenant_id = current_setting('app.tenant_id')::uuid) WITH CHECK (tenant_id = current_setting('app.tenant_id')::uuid)");
        $db->statement("REVOKE ALL ON {$partition} FROM app, platform_admin");
        $db->statement("GRANT SELECT ON {$partition} TO app, platform_admin");
    }

    public function bound(string $table, CarbonImmutable $day): string
    {
        return $table === 'audit_log' ? $day->format('Y-m-d 00:00:00+00') : $day->format('Y-m-d');
    }

    /** @return list<array{name: string, from: string|null, to: string}> oldest first; the default partition is left out */
    public function existing(string $table): array
    {
        /** @var list<object{name: string, bound: string}> $rows */
        $rows = DB::connection(self::OWNER)->select("
            SELECT c.relname AS name, pg_get_expr(c.relpartbound, c.oid) AS bound
            FROM pg_inherits i JOIN pg_class p ON p.oid = i.inhparent JOIN pg_class c ON c.oid = i.inhrelid
            WHERE p.relname = ? AND c.relkind = 'r'", [$table]);
        $out = [];
        foreach ($rows as $row) {
            if (preg_match("/FROM \((?:'([\d-]{10})[^']*'|MINVALUE)\) TO \('([\d-]{10})/", $row->bound, $m) === 1) {
                $out[] = ['name' => $row->name, 'from' => $m[1] === '' ? null : $m[1], 'to' => $m[2]];
            }
        }
        usort($out, static fn (array $a, array $b): int => $a['to'] <=> $b['to']);

        return $out;
    }

    /** How many whole months after this one have a partition, for the table that has fewer. */
    public function futureMonthsCovered(CarbonImmutable $today): int
    {
        $covered = [];
        foreach (self::TABLES as $table) {
            $ends = array_column($this->existing($table), 'to');
            $months = 0;
            while (in_array($today->utc()->startOfMonth()->addMonths($months + 2)->toDateString(), $ends, true)) {
                $months++;
            }
            $covered[] = $months;
        }

        return min($covered);
    }

    public function defaultPartitionRows(): int
    {
        return PlatformConnection::run(PlatformActor::RetentionJob, 'audit default-partition monitor', static function (): int {
            $rows = DB::connection(PlatformConnection::NAME)->scalar('SELECT (SELECT count(*) FROM audit_log_default) + (SELECT count(*) FROM audit_chain_default)');

            return is_numeric($rows) ? (int) $rows : 0;
        });
    }
}
