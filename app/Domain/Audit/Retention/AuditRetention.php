<?php

declare(strict_types=1);

namespace App\Domain\Audit\Retention;

use App\Domain\Audit\Chain\ChainVerifier;
use App\Domain\Audit\Chain\MismatchAlarm;
use App\Domain\Audit\Holds\HoldMatcher;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Settings\SettingsRepository;
use App\Support\Tenancy\PlatformActor;
use App\Support\Tenancy\PlatformConnection;
use App\Support\Tenancy\RunsWithinTenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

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
 * The seals stay for ever. A day that lost entries says how many went in these runs, and only
 * those, so a check can tell what retention removed from what somebody removed.
 *
 * The entries are the evidence of what was done to them. So a company's month is checked first,
 * and nothing of it goes while the check finds a break or a day that is not sealed.
 */
final class AuditRetention
{
    use RunsWithinTenant;

    private const OWNER = 'pgsql_migrator';

    public function __construct(
        private readonly AuditPartitions $partitions,
        private readonly SettingsRepository $settings,
        private readonly AuditLogger $audit,
        private readonly ChainVerifier $verifier,
        private readonly MismatchAlarm $alarm,
    ) {}

    /**
     * @return list<array{month_end: string, removed: int, kept: int, companies: array<string, array{removed: int, held: int}>, refused: list<string>}> refused = companies whose month did not check out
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
            $refused = [];
            if (! $dryRun) {
                $leaving = array_keys(array_filter($counts, static fn (array $c): bool => $c['removed'] > 0));
                $refused = array_values(array_filter($leaving, fn (string $tenantId): bool => ! $this->checksOut($tenantId, $partition)));
                $counts = array_diff_key($counts, array_flip($refused));
                $leaving = array_values(array_diff($leaving, $refused));
                if ($leaving !== []) {
                    $counts = array_replace($counts, $gone = $this->rebuild($partition, $leaving));
                    $this->announce($gone, $partition['to']);
                }
            }
            $done[] = ['month_end' => $partition['to'], 'removed' => array_sum(array_column($counts, 'removed')), 'kept' => array_sum(array_column($counts, 'held')), 'companies' => $counts, 'refused' => $refused];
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
     * The days that these entries are sealed under. An entry that was linked late stands under a
     * later day than its own, so the chain is asked; its own day finds one that was never linked.
     *
     * @param  array{name: string, from: string|null, to: string}  $partition
     */
    private function checksOut(string $tenantId, array $partition): bool
    {
        /** @var list<object{day: string}> $rows */
        $rows = PlatformConnection::run(PlatformActor::RetentionJob, 'Doc 17 FR-10: the days of an old audit month', static fn (): array => DB::connection(PlatformConnection::NAME)->select("
            SELECT chain_day::text AS day FROM audit_chain WHERE tenant_id = ? AND occurred_at < ?::timestamptz AND (?::text IS NULL OR occurred_at >= ?::timestamptz)
            UNION SELECT (occurred_at AT TIME ZONE 'UTC')::date::text FROM {$partition['name']} WHERE tenant_id = ? ORDER BY day",
            [$tenantId, $partition['to'].' 00:00:00+00', $partition['from'], $partition['from'] === null ? null : $partition['from'].' 00:00:00+00', $tenantId]));
        $days = array_column($rows, 'day');
        $report = $this->verifier->verify($tenantId, $days[0], $days[count($days) - 1], 'retention', $days);
        $this->alarm->raiseIfBroken($report);
        if ($report['status'] !== 'ok') {
            Log::error('audit retention left a month alone, because it does not check out', ['metric' => 'audit.retention_refused', 'tenant_id' => $tenantId, 'before' => $partition['to'], 'status' => $report['status'], 'verification_id' => $report['id']]);
        }

        return $report['status'] === 'ok';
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
            $counts = $days = [];
            $kept = 0;
            foreach ($everybody as $tenantId) {
                $db->statement("SELECT set_config('app.tenant_id', ?, true)", [$tenantId]);
                $isExpired = in_array($tenantId, $expired, true);
                $stay = $db->affectingStatement("INSERT INTO {$name}_kept SELECT a.* FROM {$name} a WHERE a.tenant_id = ?".($isExpired ? ' AND '.HoldMatcher::entry('a') : ''), [$tenantId]);
                $kept += $stay;
                if ($isExpired) {
                    $total = $db->scalar("SELECT count(*) FROM {$name} WHERE tenant_id = ?", [$tenantId]);
                    $counts[$tenantId] = ['removed' => (is_numeric($total) ? (int) $total : 0) - $stay, 'held' => $stay];
                    /** @var list<object{day: string, n: int}> $gone */
                    $gone = $db->select("
                        SELECT c.chain_day::text AS day, count(*) AS n
                        FROM {$name} a JOIN audit_chain c ON c.tenant_id = a.tenant_id AND c.audit_id = a.id AND c.occurred_at = a.occurred_at
                        WHERE a.tenant_id = ? AND NOT EXISTS (SELECT 1 FROM {$name}_kept k WHERE k.id = a.id) GROUP BY c.chain_day", [$tenantId]);
                    $days[$tenantId] = array_column($gone, 'n', 'day');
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

            // Counted from the rows that went, never from what is missing now.
            foreach ($days as $tenantId => $gone) {
                $db->statement("SELECT set_config('app.tenant_id', ?, true)", [$tenantId]);
                foreach ($gone as $day => $n) {
                    $db->update('UPDATE audit_day_seals SET expired_at = now(), expired_count = coalesce(expired_count, 0) + ? WHERE tenant_id = ? AND day = ?', [$n, $tenantId, $day]);
                }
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
