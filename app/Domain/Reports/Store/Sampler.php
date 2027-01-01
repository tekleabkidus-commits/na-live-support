<?php

declare(strict_types=1);

namespace App\Domain\Reports\Store;

use App\Domain\Reports\Registry\MetricRegistry;
use App\Domain\Reports\Sources\EventTime;
use App\Domain\Reports\Sources\FactSources;
use App\Domain\Reports\Support\Cast;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * NFR-06: every night a sample of the numbers is worked out again from the events and compared with what is stored. One
 * difference is one too many: it raises the alarm and takes the badge from the pages until a later check is clean.
 *
 * Two looks, because a number can go wrong in two places: is what is stored about an object what its history says, and is
 * what a bucket says what its facts add up to? What was found wrong is put right after it was written down.
 */
final class Sampler
{
    /** How many objects of each kind; how many hours, half as many days, a fifth as many months. */
    private const OBJECTS = 60;

    private const BUCKETS = 300;

    private const DETAILS = 50;

    public function __construct(
        private readonly TenantContext $context,
        private readonly FactSources $sources,
        private readonly Touches $touches,
        private readonly Aggregator $aggregator,
        private readonly MetricRegistry $registry,
        private readonly ReportClock $clock,
        private readonly ReportState $state,
        private readonly Turn $turn,
    ) {}

    /** @return array{checked: int, drifted: int, families: list<string>} */
    public function check(int $objects = self::OBJECTS, int $buckets = self::BUCKETS): array
    {
        return DB::transaction(function () use ($objects, $buckets): array {
            $this->turn->take(); // nobody writes while we compare
            $this->sources->forget();
            $checked = 0;
            $wrong = [];
            $begins = $this->clock->historyBeginsUs();
            foreach (array_keys(FactSources::MAP) as $type) {
                foreach ($this->pick($type, $objects, $begins) as $id) {
                    $facts = $this->compare($type, $id, $begins);
                    if ($facts !== [] && $this->moves($type, $id)) {
                        $this->touches->add([[$type, $id]]);

                        continue; // not checked: it says neither that all is well nor that something is wrong
                    }
                    $checked++;
                    if ($facts !== []) {
                        $wrong[] = ['what' => 'object', 'source' => $type, 'id' => $id, 'facts' => $facts];
                        $this->touches->add([[$type, $id]]);
                    }
                }
            }
            foreach (['hour' => $buckets, 'day' => intdiv($buckets, 2), 'month' => intdiv($buckets, 5)] as $grain => $many) {
                [$looked, $bad] = $this->buckets($grain, $many, $begins);
                $checked += $looked;
                foreach ($bad as $bucket) {
                    $wrong[] = ['what' => $grain, 'id' => $bucket['bucket'], 'facts' => [$bucket['fact']]];
                    $this->aggregator->anew($bucket['fact'], $bucket['bucket'], $bucket['ends']); // from the facts, never from the step below, which may be the wrong one
                }
            }

            $facts = array_values(array_unique(array_merge([], ...array_column($wrong, 'facts'))));
            $families = $this->families($facts);
            DB::table('report_checks')->insert([
                'id' => (string) Str::uuid7(), 'tenant_id' => $this->context->tenantId(), 'checked' => $checked, 'drifted' => count($wrong),
                'families' => Cast::toPgArray($families), 'details' => json_encode(array_slice($wrong, 0, self::DETAILS), JSON_THROW_ON_ERROR),
            ]);
            if ($wrong !== []) {
                Log::critical('reports: what is stored differs from what the events say', ['metric' => 'reports.drift', 'tenant_id' => $this->context->tenantId(), 'checked' => $checked, 'drifted' => count($wrong), 'families' => $families, 'first' => array_slice($wrong, 0, 5)]);
            }

            return ['checked' => $checked, 'drifted' => count($wrong), 'families' => $families];
        });
    }

    /**
     * Some objects of the last weeks by chance, half from the truth (something may be missing in the store) and half from
     * the store (something may be there that should not). What still waits to be counted is not wrong yet, and a day that is
     * still running — a widget's, a line's, the platform's — grows while we look.
     *
     * @return list<string>
     */
    private function pick(string $type, int $many, int $begins): array
    {
        $tenantId = $this->context->tenantId();
        $source = $this->sources->get($type);
        $half = intdiv($many + 1, 2);
        /** @var list<object{id: string}> $rows */
        $rows = DB::select("WITH truth AS (SELECT q.i AS id FROM ({$source->allIdsSql()}{$source->within()}) AS q(i)),
                     picked AS ((SELECT id FROM truth ORDER BY random() LIMIT {$half})
                          UNION (SELECT id FROM (SELECT DISTINCT source_id AS id FROM report_facts WHERE tenant_id = ? AND source_type = ? AND occurred_at >= 'epoch'::timestamptz + ? * interval '1 microsecond') s ORDER BY random() LIMIT {$half}))
              SELECT p.id FROM picked p WHERE NOT EXISTS (SELECT 1 FROM report_touches t WHERE t.tenant_id = ? AND t.source_type = ? AND t.source_id = p.id)
                 AND right(p.id, 10) NOT IN ((clock_timestamp() AT TIME ZONE 'UTC')::date::text, (clock_timestamp() AT TIME ZONE ?)::date::text)",
            [$tenantId, 'infinity', gmdate('Y-m-d H:i:sP', max(intdiv($begins, 1_000_000), intdiv($this->clock->nowUs(), 1_000_000) - 35 * 86_400)), $tenantId, $type, $begins, $tenantId, $type, $this->clock->timezone()]);

        return array_map(static fn (object $row): string => $row->id, $rows);
    }

    /**
     * Something happened to it, or to the ticket or the chat it hangs on, a moment ago, and the word about it may still be on
     * its way through the queues. It is counted again and looked at another night.
     */
    private function moves(string $type, string $id): bool
    {
        $names = [preg_match('/[0-9a-f]{8}-[0-9a-f-]{27}/', $id, $m) === 1 ? $m[0] : null];
        foreach ($this->sources->get($type)->facts($id) as $fact) {
            array_push($names, ...array_filter([$fact->ticketId, $fact->conversationId]));
        }
        /** @var object{ticket_id: ?string, conversation_id: ?string} $row */
        foreach (DB::select('SELECT DISTINCT ticket_id, conversation_id FROM report_facts WHERE tenant_id = ? AND source_type = ? AND source_id = ?', [$this->context->tenantId(), $type, $id]) as $row) {
            array_push($names, ...array_filter([$row->ticket_id, $row->conversation_id]));
        }
        $names = array_unique(array_filter($names));
        if ($names === []) {
            return false; // a whole past day, which no single event is about
        }
        $like = '{'.implode(',', array_map(static fn (string $name): string => '"%'.addcslashes($name, '%_\\"').'%"', array_unique($names))).'}';

        return DB::selectOne("SELECT 1 AS yes WHERE EXISTS (SELECT 1 FROM outbox WHERE tenant_id = ? AND occurred_at > clock_timestamp() - interval '1 hour' AND payload::text LIKE ANY(?::text[]))
              OR EXISTS (SELECT 1 FROM events WHERE tenant_id = ? AND occurred_at > clock_timestamp() - interval '1 hour' AND payload::text LIKE ANY(?::text[]))", [$this->context->tenantId(), $like, $this->context->tenantId(), $like]) !== null;
    }

    /** @return list<string> the facts in which the store and the history differ */
    private function compare(string $type, string $id, int $begins): array
    {
        $count = [];
        foreach ($this->sources->get($type)->facts($id) as $fact) {
            $row = $fact->row();
            if ($row['at_us'] >= $begins) {
                $key = Cast::str($row['fact']).'|'.Cast::str($row['row_hash']);
                $count[$key] = ($count[$key] ?? 0) + 1;
            }
        }
        $spoiled = [];
        $columns = 'id, fact, value, department_id, queue_id, team_ids, agent_id, channel, language, priority, tags, rg, dims, ticket_id, conversation_id, ref_type, ref_id, row_hash';
        /** @var object{id: string, fact: string, at_us: int|string, value: string, department_id: ?string, queue_id: ?string, team_ids: string, agent_id: ?string, channel: ?string, language: ?string, priority: ?string, tags: string, rg: bool, dims: string, ticket_id: ?string, conversation_id: ?string, ref_type: ?string, ref_id: ?string, row_hash: string} $row */
        foreach (DB::select("SELECT {$columns}, ".EventTime::us('occurred_at')." AS at_us FROM report_facts WHERE tenant_id = ? AND source_type = ? AND source_id = ? AND occurred_at >= 'epoch'::timestamptz + ? * interval '1 microsecond'",
            [$this->context->tenantId(), $type, $id, $begins]) as $row) {
            $hash = Cast::str(Fact::stored($row)->row()['row_hash']); // from what stands there, not from what the row says of itself
            $key = $row->fact.'|'.$hash;
            $count[$key] = ($count[$key] ?? 0) - 1;
            if ($hash !== $row->row_hash) {
                $spoiled[] = $row->id;
            }
        }
        if ($spoiled !== []) {
            DB::table('report_facts')->whereIn('id', $spoiled)->update(['row_hash' => '']); // so that the next count replaces it
        }

        return array_values(array_unique(array_map(static fn (string $key): string => explode('|', $key)[0], array_keys(array_filter($count, static fn (int $n): bool => $n !== 0)))));
    }

    /**
     * Some buckets by chance, each added up again from the step below: the hour from its facts, the day from its hours, the
     * month from its days.
     *
     * @return array{0: int, 1: list<array{fact: string, bucket: string, ends: string}>} how many were looked at, and the wrong ones
     */
    private function buckets(string $grain, int $many, int $begins): array
    {
        $tenantId = $this->context->tenantId();
        $zone = $this->clock->timezone();
        $until = Cast::str($this->state->get('months')['closed_until'] ?? null);
        if ($grain === 'month' && $until === null) {
            return [0, []];
        }
        // From the first whole month whose facts are all there: what is older has nothing below it any more.
        $first = "date_trunc('month', 'epoch'::timestamptz + ? * interval '1 microsecond' + interval '32 days', ?)";
        $below = match ($grain) {
            'hour' => "SELECT DISTINCT fact, bucket AS at FROM report_facts WHERE tenant_id = ? AND bucket >= {$first}",
            'day' => "SELECT DISTINCT metric AS fact, date_trunc('day', bucket, '{$zone}') AS at FROM reports_aggregates WHERE tenant_id = ? AND grain = 'hour' AND bucket >= {$first}",
            default => "SELECT DISTINCT metric AS fact, date_trunc('month', bucket, '{$zone}') AS at FROM reports_aggregates WHERE tenant_id = ? AND grain = 'day' AND bucket >= {$first} AND bucket < '{$until}'::timestamptz",
        };
        /** @var list<object{fact: string, bucket: string, ends: string}> $picked */
        $picked = DB::select("SELECT p.fact, p.at::text AS bucket, ((p.at AT TIME ZONE ? + interval '1 {$grain}') AT TIME ZONE ?)::text AS ends FROM (
                 SELECT u.fact, u.at FROM ({$below} UNION SELECT metric, bucket FROM reports_aggregates WHERE tenant_id = ? AND grain = ? AND bucket >= {$first}) u ORDER BY random() LIMIT {$many}) p",
            [$zone, $zone, $tenantId, $begins, $zone, $tenantId, $grain, $begins, $zone]);

        $bad = [];
        foreach ($picked as $bucket) {
            $parts = $grain === 'hour'
                ? ['report_facts WHERE tenant_id = ? AND fact = ? AND bucket = ?::timestamptz', 'count(*)', 'sum(value)', 'min(value)', 'max(value)', [$tenantId, $bucket->fact, $bucket->bucket]]
                : ['reports_aggregates WHERE tenant_id = ? AND metric = ? AND grain = ? AND bucket >= ?::timestamptz AND bucket < ?::timestamptz', 'sum(n)', 'sum(total)', 'min(lowest)', 'max(highest)',
                    [$tenantId, $bucket->fact, $grain === 'day' ? 'hour' : 'day', $bucket->bucket, $bucket->ends]];
            $hash = $grain === 'hour' ? 'md5(row(department_id, queue_id, team_ids, agent_id, channel, language, priority, tags, rg, dims)::text)' : 'dims_hash';
            /** @var object{same: bool} $row */
            $row = DB::selectOne("WITH again AS (SELECT {$hash} AS h, {$parts[1]} AS n, trim_scale({$parts[2]}) AS total, trim_scale({$parts[3]}) AS lowest, trim_scale({$parts[4]}) AS highest FROM {$parts[0]} GROUP BY 1),
                         kept AS (SELECT dims_hash AS h, n, trim_scale(total) AS total, trim_scale(lowest) AS lowest, trim_scale(highest) AS highest FROM reports_aggregates WHERE tenant_id = ? AND metric = ? AND grain = ? AND bucket = ?::timestamptz)
                  SELECT NOT EXISTS (SELECT 1 FROM again a FULL JOIN kept k ON k.h = a.h WHERE (a.n, a.total, a.lowest, a.highest) IS DISTINCT FROM (k.n, k.total, k.lowest, k.highest)) AS same",
                [...$parts[5], $tenantId, $bucket->fact, $grain, $bucket->bucket]);
            if (! $row->same || ! $this->spreadFits($grain, $bucket)) {
                $bad[] = ['fact' => $bucket->fact, 'bucket' => $bucket->bucket, 'ends' => $bucket->ends];
            }
        }

        return [count($picked), $bad];
    }

    /**
     * The spread a median is read from must hold exactly as many values as were counted, and add up to the total.
     *
     * @param  object{fact: string, bucket: string, ends: string}  $bucket
     */
    private function spreadFits(string $grain, object $bucket): bool
    {
        return DB::selectOne('SELECT 1 AS wrong FROM reports_aggregates a CROSS JOIN LATERAL (SELECT sum(d.value::bigint) AS n, sum(d.key::numeric * d.value::bigint) AS total FROM jsonb_each_text(a.dist) d) s
              WHERE a.tenant_id = ? AND a.metric = ? AND a.grain = ? AND a.bucket = ?::timestamptz AND a.dist IS NOT NULL AND (s.n <> a.n OR s.total <> a.total) LIMIT 1', [$this->context->tenantId(), $bucket->fact, $grain, $bucket->bucket]) === null;
    }

    /**
     * @param  list<string>  $facts
     * @return list<string> the report families whose numbers are made of these facts
     */
    private function families(array $facts): array
    {
        $families = [];
        foreach ($this->registry->working() as $metric) {
            if (! $metric->live() && array_intersect($metric->facts(), $facts) !== []) {
                $families[$metric->family] = true;
            }
        }

        return array_keys($families);
    }
}
