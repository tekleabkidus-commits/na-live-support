<?php

declare(strict_types=1);

namespace App\Domain\Reports\Store;

use App\Domain\Reports\Registry\FactCatalog;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Doc 15 FR-04: builds the hour buckets from the facts, the days from the hours and the closed months from the days.
 * Always a whole bucket anew, never "add one": that is what makes a late or repeated event harmless (AC-06).
 *
 * `dist` keeps how often each value occurred, so a median over any range is exact and not a median of medians (P15-3).
 */
final class Aggregator
{
    private const DIMS = 'department_id, queue_id, team_ids, agent_id, channel, language, priority, tags, rg, dims';

    public function __construct(
        private readonly TenantContext $context,
        private readonly ReportClock $clock,
        private readonly ReportState $state,
        private readonly FactCatalog $catalog,
        private readonly Turn $turn,
    ) {}

    /** @param list<array{fact: string, bucket: string}> $hours */
    public function refresh(array $hours): void
    {
        DB::statement('SET LOCAL jit = off'); // compiling these short statements takes longer than running them
        foreach (array_chunk($hours, 1000) as $chunk) {
            $this->hours($chunk);
            $this->days($chunk);
            $this->months($chunk);
        }
    }

    /** Every bucket of one fact that begins in the stretch, built again from the facts: the hours, and the days and months over them. */
    public function anew(string $fact, string $from, string $until): void
    {
        $tenantId = $this->context->tenantId();
        /** @var list<object{bucket: string}> $hours */
        $hours = DB::select("SELECT bucket::text AS bucket FROM report_facts WHERE tenant_id = ? AND fact = ? AND bucket < ?::timestamptz AND bucket >= date_trunc('hour', ?::timestamptz)
                 UNION SELECT bucket::text FROM reports_aggregates WHERE tenant_id = ? AND metric = ? AND bucket < ?::timestamptz AND bucket >= date_trunc('hour', ?::timestamptz)",
            [$tenantId, $fact, $until, $from, $tenantId, $fact, $until, $from]);
        $this->refresh(array_map(static fn (object $row): array => ['fact' => $fact, 'bucket' => $row->bucket], $hours));
    }

    /** @param list<array{fact: string, bucket: string}> $hours */
    private function hours(array $hours): void
    {
        $tenantId = $this->context->tenantId();
        $wanted = json_encode($hours, JSON_THROW_ON_ERROR);

        DB::delete(<<<'SQL'
            DELETE FROM reports_aggregates a USING jsonb_to_recordset(?::jsonb) AS t(fact text, bucket timestamptz)
             WHERE a.tenant_id = ? AND a.grain = 'hour' AND a.metric = t.fact AND a.bucket = t.bucket
            SQL, [$wanted, $tenantId]);

        DB::insert(sprintf(<<<'SQL'
            INSERT INTO reports_aggregates (id, tenant_id, metric, grain, bucket, %1$s, dims_hash, n, total, lowest, highest, dist)
            SELECT gen_random_uuid(), ?, v.fact, 'hour', v.bucket, %1$s, md5(row(%1$s)::text), sum(v.c), sum(v.c * v.value), min(v.value), max(v.value),
                   CASE WHEN v.fact = ANY(?::text[]) THEN jsonb_object_agg(trim_scale(v.value)::text, v.c) END
              FROM (SELECT f.fact, f.bucket, %1$s, f.value, count(*) AS c
                      FROM report_facts f JOIN jsonb_to_recordset(?::jsonb) AS t(fact text, bucket timestamptz) ON f.fact = t.fact AND f.bucket = t.bucket
                     WHERE f.tenant_id = ?
                     GROUP BY f.fact, f.bucket, %1$s, f.value) v
             GROUP BY v.fact, v.bucket, %1$s
            SQL, self::DIMS), [$tenantId, '{'.implode(',', $this->catalog->distributed()).'}', $wanted, $tenantId]);
    }

    /** @param list<array{fact: string, bucket: string}> $hours */
    private function days(array $hours): void
    {
        $this->rollUp('hour', 'day', $hours, null);
    }

    /**
     * Only months that are closed are stored; the running month is read from its days.
     *
     * @param  list<array{fact: string, bucket: string}>  $hours
     */
    private function months(array $hours): void
    {
        $closedUntil = $this->state->get('months')['closed_until'] ?? null;
        if (is_string($closedUntil)) {
            $this->rollUp('day', 'month', $hours, $closedUntil);
        }
    }

    /**
     * The nightly half: every month that ended and is not stored yet. In its turn, because the projector asks which months are
     * closed: a late event that is counted while a month is being summed would be in neither.
     */
    public function closeMonths(): void
    {
        DB::transaction(function (): void {
            $this->turn->take();
            $this->closeInTurn();
        });
    }

    private function closeInTurn(): void
    {
        $zone = $this->clock->timezone();
        $tenantId = $this->context->tenantId();
        /** @var object{until: string} $now */
        $now = DB::selectOne("SELECT date_trunc('month', clock_timestamp(), ?)::text AS until", [$zone]);
        $from = $this->state->get('months')['closed_until'] ?? null;
        if ($from === $now->until) {
            return;
        }
        /** @var list<object{fact: string, bucket: string}> $open */
        $open = DB::select(
            "SELECT DISTINCT metric AS fact, date_trunc('month', bucket, ?)::text AS bucket FROM reports_aggregates
              WHERE tenant_id = ? AND grain = 'day' AND bucket < ?::timestamptz".(is_string($from) ? ' AND bucket >= ?::timestamptz' : ''),
            [$zone, $tenantId, $now->until, ...(is_string($from) ? [$from] : [])],
        );
        $this->rollUp('day', 'month', array_map(static fn (object $row): array => ['fact' => $row->fact, 'bucket' => $row->bucket], $open), $now->until);
        $this->state->put('months', ['closed_until' => $now->until]);
    }

    /**
     * @param  'hour'|'day'  $from
     * @param  'day'|'month'  $to
     * @param  list<array{fact: string, bucket: string}>  $touched
     */
    private function rollUp(string $from, string $to, array $touched, ?string $before): void
    {
        if ($touched === []) {
            return;
        }
        $zone = $this->clock->timezone();
        $tenantId = $this->context->tenantId();
        $targets = <<<SQL
            targets AS (
                SELECT DISTINCT t.fact, date_trunc('{$to}', t.bucket, :zone) AS bucket,
                       (date_trunc('{$to}', t.bucket, :zone) AT TIME ZONE :zone + interval '1 {$to}') AT TIME ZONE :zone AS ends
                  FROM jsonb_to_recordset(CAST(:wanted AS jsonb)) AS t(fact text, bucket timestamptz)
                 WHERE CAST(:before AS timestamptz) IS NULL OR t.bucket < CAST(:before AS timestamptz))
            SQL;
        $bind = ['zone' => $zone, 'wanted' => json_encode($touched, JSON_THROW_ON_ERROR), 'before' => $before, 'tenant' => $tenantId];

        $this->run("WITH {$targets} DELETE FROM reports_aggregates a USING targets t
                     WHERE a.tenant_id = :tenant AND a.grain = '{$to}' AND a.metric = t.fact AND a.bucket = t.bucket", $bind);

        $dims = self::DIMS;
        // OFFSET 0 makes PostgreSQL look up each stretch in the index. Left to itself it reads the whole table, which is kept
        // for ever, for every few seconds of work (NFR-03).
        $this->run(<<<SQL
            WITH {$targets},
            parts AS (
                SELECT t.bucket AS into_bucket, a.* FROM targets t
                 CROSS JOIN LATERAL (SELECT r.* FROM reports_aggregates r
                                      WHERE r.tenant_id = :tenant AND r.grain = '{$from}' AND r.metric = t.fact AND r.bucket >= t.bucket AND r.bucket < t.ends OFFSET 0) a)
            INSERT INTO reports_aggregates (id, tenant_id, metric, grain, bucket, {$dims}, dims_hash, n, total, lowest, highest, dist)
            SELECT gen_random_uuid(), :tenant, s.metric, '{$to}', s.into_bucket, {$dims}, s.dims_hash, s.n, s.total, s.lowest, s.highest,
                   CASE WHEN s.dists IS NULL THEN NULL WHEN cardinality(s.dists) = 1 THEN s.dists[1]
                        ELSE (SELECT jsonb_object_agg(v.key, v.c) FROM (SELECT d.key, sum(d.value::bigint) AS c FROM unnest(s.dists) AS o(one), jsonb_each_text(o.one) d GROUP BY d.key) v) END
              FROM (SELECT metric, into_bucket, {$dims}, dims_hash, sum(n) AS n, sum(total) AS total, min(lowest) AS lowest, max(highest) AS highest, array_agg(dist) FILTER (WHERE dist IS NOT NULL) AS dists
                      FROM parts GROUP BY metric, into_bucket, {$dims}, dims_hash) s
            SQL, $bind);
    }

    /**
     * Named placeholders that repeat, turned into the positional ones PDO sends to Postgres.
     *
     * @param  array<string, string|null>  $bind
     */
    private function run(string $sql, array $bind): void
    {
        $values = [];
        $sql = (string) preg_replace_callback('/(?<![:\w]):(zone|wanted|before|tenant)\b/', static function (array $m) use ($bind, &$values): string {
            $values[] = $bind[$m[1]];

            return '?';
        }, $sql);
        DB::affectingStatement($sql, $values);
    }
}
