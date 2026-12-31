<?php

declare(strict_types=1);

namespace App\Domain\Audit\Retention;

use App\Domain\Audit\Holds\HoldMatcher;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Settings\SettingsRepository;
use App\Support\Tenancy\PlatformActor;
use App\Support\Tenancy\PlatformConnection;
use App\Support\Tenancy\RunsWithinTenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Removes audit entries that are older than a company keeps them (Doc 17 FR-10, FR-11, EC-03).
 *
 * OFF BY DEFAULT: the schedule runs it only with AUDIT_RETENTION_SCHEDULED=true.
 *
 * No role of the application can delete an entry, so this is table surgery by the owner of the
 * tables: a month is rebuilt with the entries that stay (another company keeps them longer, or a
 * hold covers them), and the old table is dropped. Everything about one month is one transaction,
 * and the first thing it takes is a lock on the holds: a hold made a second before is seen, and
 * one that is being made now waits until the month is done.
 *
 * The seals stay for ever. A day that lost entries says how many, so a check can tell what
 * retention removed from what somebody removed.
 */
final class AuditRetention
{
    use RunsWithinTenant;

    private const OWNER = 'pgsql_migrator';

    public function __construct(
        private readonly AuditPartitions $partitions,
        private readonly SettingsRepository $settings,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return list<array{month_end: string, removed: int, kept: int, companies: array<string, array{removed: int, held: int}>}>
     */
    public function run(CarbonImmutable $today, bool $dryRun): array
    {
        $floor = $today->utc()->startOfMonth()->subMonths(config()->integer('audit.retention.floor_months'))->toDateString();
        $done = [];
        foreach ($this->partitions->existing('audit_log') as $partition) {
            if ($partition['to'] > $floor) {
                continue;
            }
            $expired = $this->companiesPast($partition['name'], $partition['to'], $today);
            if ($expired === []) {
                continue;
            }
            $counts = $this->count($partition['name'], $expired);
            $removed = array_sum(array_column($counts, 'removed'));
            if ($removed > 0 && ! $dryRun) {
                $counts = $this->rebuild($partition, $expired);
                $removed = array_sum(array_column($counts, 'removed'));
                $this->announce($counts, $partition['to']);
            }
            $done[] = ['month_end' => $partition['to'], 'removed' => $removed, 'kept' => array_sum(array_column($counts, 'held')), 'companies' => $counts];
        }

        return $done;
    }

    /** @return list<string> companies with entries here that are past their own period */
    private function companiesPast(string $partition, string $to, CarbonImmutable $today): array
    {
        /** @var list<object{tenant_id: string}> $companies */
        $companies = PlatformConnection::run(PlatformActor::RetentionJob, 'Doc 17 FR-10: companies in an old audit month', static fn (): array => DB::connection(PlatformConnection::NAME)->select("SELECT DISTINCT tenant_id FROM {$partition}"));

        return array_values(array_filter(array_column($companies, 'tenant_id'), function (string $tenantId) use ($to, $today): bool {
            $months = $this->withinTenant($tenantId, fn (): mixed => $this->settings->get('audit.retention.months'));
            $keep = max(config()->integer('audit.retention.floor_months'), is_int($months) ? $months : 0);

            return $to <= $today->utc()->startOfMonth()->subMonths($keep)->toDateString();
        }));
    }

    /**
     * @param  list<string>  $companies
     * @return array<string, array{removed: int, held: int}>
     */
    private function count(string $partition, array $companies): array
    {
        $marks = implode(',', array_fill(0, count($companies), '?'));
        $held = HoldMatcher::entry('a');
        /** @var list<object{tenant_id: string, removed: int, held: int}> $rows */
        $rows = PlatformConnection::run(PlatformActor::RetentionJob, 'Doc 17 FR-10: count an old audit month', static fn (): array => DB::connection(PlatformConnection::NAME)->select("
            SELECT a.tenant_id, count(*) FILTER (WHERE NOT {$held}) AS removed, count(*) FILTER (WHERE {$held}) AS held
            FROM {$partition} a WHERE a.tenant_id IN ({$marks}) GROUP BY a.tenant_id", $companies));

        return array_map(static fn (object $r): array => ['removed' => $r->removed, 'held' => $r->held], array_column($rows, null, 'tenant_id'));
    }

    /**
     * @param  array{name: string, from: string|null, to: string}  $partition
     * @param  list<string>  $expired
     * @return array<string, array{removed: int, held: int}>
     */
    private function rebuild(array $partition, array $expired): array
    {
        $db = DB::connection(self::OWNER);
        $name = $partition['name'];

        return $db->transaction(function () use ($db, $name, $partition, $expired): array {
            $db->statement('LOCK TABLE audit_holds IN SHARE MODE');
            /** @var list<string> $everybody */
            $everybody = PlatformConnection::run(PlatformActor::RetentionJob, 'Doc 17 FR-10: companies in an old audit month', static fn (): array => DB::connection(PlatformConnection::NAME)->table($name)->distinct()->pluck('tenant_id')->all());

            $db->statement("CREATE TABLE {$name}_kept (LIKE {$name} INCLUDING DEFAULTS INCLUDING CONSTRAINTS)");
            // While it is empty: the check that ATTACH would make for the whole table reads `tenants`
            // under row-level security and would see one company only.
            $db->statement("SELECT set_config('app.tenant_id', ?, true)", [$everybody[0]]);
            $db->statement("ALTER TABLE {$name}_kept ADD FOREIGN KEY (tenant_id) REFERENCES tenants (id)");
            $counts = [];
            $kept = 0;
            foreach ($everybody as $tenantId) {
                $db->statement("SELECT set_config('app.tenant_id', ?, true)", [$tenantId]);
                $isExpired = in_array($tenantId, $expired, true);
                $stay = $db->affectingStatement("INSERT INTO {$name}_kept SELECT a.* FROM {$name} a WHERE a.tenant_id = ?".($isExpired ? ' AND '.HoldMatcher::entry('a') : ''), [$tenantId]);
                $kept += $stay;
                if ($isExpired) {
                    $total = $db->scalar("SELECT count(*) FROM {$name} WHERE tenant_id = ?", [$tenantId]);
                    $counts[$tenantId] = ['removed' => (is_numeric($total) ? (int) $total : 0) - $stay, 'held' => $stay];
                }
            }

            $db->statement("ALTER TABLE audit_log DETACH PARTITION {$name}");
            $db->statement("DROP TABLE {$name}");
            if ($kept === 0) {
                $db->statement("DROP TABLE {$name}_kept");
            } else {
                $db->statement("ALTER TABLE {$name}_kept RENAME TO {$name}");
                $db->statement(sprintf(
                    'ALTER TABLE audit_log ATTACH PARTITION %s FOR VALUES FROM (%s) TO (\'%s\')', $name,
                    $partition['from'] === null ? 'MINVALUE' : "'{$partition['from']} 00:00:00+00'", $partition['to'].' 00:00:00+00',
                ));
                AuditPartitions::protect($name);
            }

            foreach (array_keys($counts) as $tenantId) {
                $db->statement("SELECT set_config('app.tenant_id', ?, true)", [$tenantId]);
                $db->update('
                    UPDATE audit_day_seals s SET expired_at = now(), expired_count = gone.n
                    FROM (SELECT c.chain_day, count(*) AS n FROM audit_chain c
                          WHERE c.tenant_id = ? AND c.occurred_at < ?::timestamptz
                            AND NOT EXISTS (SELECT 1 FROM audit_log a WHERE a.id = c.audit_id AND a.occurred_at = c.occurred_at)
                          GROUP BY c.chain_day) gone
                    WHERE s.tenant_id = ? AND s.day = gone.chain_day', [$tenantId, $partition['to'].' 00:00:00+00', $tenantId]);
            }

            return $counts;
        });
    }

    /** @param array<string, array{removed: int, held: int}> $counts */
    private function announce(array $counts, string $before): void
    {
        foreach ($counts as $tenantId => $count) {
            if ($count['removed'] > 0) {
                $this->withinTenant($tenantId, fn () => $this->audit->record('audit.retention.executed', 'partition', null, AuditActor::System, ['before' => $before, 'entries_removed' => $count['removed'], 'entries_held' => $count['held']]));
            }
        }
    }
}
