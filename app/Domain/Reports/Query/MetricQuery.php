<?php

declare(strict_types=1);

namespace App\Domain\Reports\Query;

use App\Domain\Reports\Registry\Dimensions;
use App\Domain\Reports\Registry\Measure;
use App\Domain\Reports\Registry\Metric;
use App\Domain\Reports\Registry\MetricRegistry;
use App\Domain\Reports\Store\ReportClock;
use App\Domain\Reports\Store\ReportState;
use App\Domain\Reports\Support\Cast;
use App\Support\Settings\SettingsRepository;
use App\Support\Tenancy\TenantContext;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Support\Facades\DB;

/**
 * Doc 15 T-04 — MetricQuery(key, range, grain, dimensions, filters, viewer): the only way from a key to a number. Pages,
 * dashboards, exports, schedules, the API and wall screens all call it, so two of them cannot show two numbers (US-01).
 *
 * It reads reports_aggregates and nothing else (NFR-01), and the viewer's scope is a condition of the query, never a
 * selection afterwards (SEC-01).
 */
final class MetricQuery
{
    private const MAX_GROUPS = 500;

    public function __construct(
        private readonly TenantContext $context,
        private readonly MetricRegistry $registry,
        private readonly ReportClock $clock,
        private readonly ReportState $state,
        private readonly SettingsRepository $settings,
    ) {}

    /** One number for the whole range. */
    public function total(string $key, ReportRange $range, ReportFilters $filters, ReportViewer $viewer): MetricRow
    {
        $row = $this->rows($key, $range, null, [], $filters, $viewer)[0] ?? new MetricRow([], null, 0);

        return $row->value === null && $row->of === null && $this->zeroIsTrue($this->registry->get($key)) ? new MetricRow([], 0.0, 0) : $row; // "none" is an answer
    }

    /**
     * The number over time, one row per bucket of the grain, in order, without gaps. A count in a bucket where nothing
     * happened is 0; a bucket that has not begun is null; a median or rate of nothing is null (§8 "honest empty").
     *
     * @return list<MetricRow>
     */
    public function series(string $key, ReportRange $range, string $grain, ReportFilters $filters, ReportViewer $viewer): array
    {
        $metric = $this->registry->get($key);
        if ($metric->daily && $grain === 'hour') {
            $grain = 'day';
        }
        $found = [];
        foreach ($this->rows($key, $range, $grain, [], $filters, $viewer) as $row) {
            $found[(string) $row->at] = $row;
        }

        return $this->filled($metric, $range, $grain, $found);
    }

    /**
     * @param  array<string, MetricRow>  $found  by the beginning of the bucket
     * @return list<MetricRow>
     */
    private function filled(Metric $metric, ReportRange $range, string $grain, array $found): array
    {
        $now = $this->now();
        $out = [];
        $running = null;
        foreach ($range->buckets($grain) as $bucket) {
            $at = $bucket->format(DateTimeInterface::ATOM);
            $row = $found[$at] ?? null;
            if ($bucket > $now) {
                $out[] = new MetricRow([], null, 0, at: $at);
            } elseif ($metric->of->op === 'running' && $metric->kind === 'value') {
                $running = $row ?? $running;
                $out[] = new MetricRow([], $running->value ?? 0.0, (int) ($running->value ?? 0), at: $at);
            } else {
                $out[] = $row ?? new MetricRow([], $this->zeroIsTrue($metric) ? 0.0 : null, 0, at: $at);
            }
        }

        return $out;
    }

    /**
     * The number cut by one or two dimensions, largest first, ties by the group's own value (EC-12).
     *
     * @param  list<string>  $by
     * @return list<MetricRow>
     */
    public function breakdown(string $key, ReportRange $range, array $by, ReportFilters $filters, ReportViewer $viewer, int $limit = self::MAX_GROUPS): array
    {
        $rows = $this->rows($key, $range, null, $by, $filters, $viewer);
        usort($rows, static fn (MetricRow $a, MetricRow $b): int => ($b->value ?? -INF) <=> ($a->value ?? -INF) ?: strcmp(implode('|', $a->group), implode('|', $b->group)));

        return array_slice($rows, 0, $limit);
    }

    /**
     * series() of every value of one dimension at once, for the lines and the small lines of a ranking.
     *
     * @return array<string, list<MetricRow>> by value; '' = none
     */
    public function seriesBy(string $key, ReportRange $range, string $grain, string $dimension, ReportFilters $filters, ReportViewer $viewer): array
    {
        $metric = $this->registry->get($key);
        if ($metric->daily && $grain === 'hour') {
            $grain = 'day';
        }
        $found = [];
        foreach ($this->rows($key, $range, $grain, [$dimension], $filters, $viewer) as $row) {
            $found[$row->group[$dimension] ?? ''][(string) $row->at] = $row;
        }

        return array_map(fn (array $rows): array => $this->filled($metric, $range, $grain, $rows), $found);
    }

    /**
     * Cut by the weekday (1 = Monday) and the hour of the company's clock, for the heat map (FR-13).
     *
     * @return list<MetricRow>
     */
    public function heatmap(string $key, ReportRange $range, ReportFilters $filters, ReportViewer $viewer): array
    {
        $metric = $this->registry->get($key);
        if ($metric->daily || $metric->of->op === 'running') {
            throw MetricRefused::dimension($key, 'hour');
        }

        return $this->rows($key, $range, 'hour', ['@weekday', '@hour'], $filters, $viewer);
    }

    /**
     * The money side of a metric by currency.
     *
     * @return list<MetricRow>
     */
    public function spent(Metric $metric, ReportRange $range, ReportFilters $filters, ReportViewer $viewer): array
    {
        $this->permit($metric, [], $filters, $viewer);

        return array_values($this->measure($metric->of, $range, null, ['currency'], $filters, $viewer));
    }

    /**
     * May this viewer see this number cut this way? Throws the reason when not. Every surface asks this one method (BR-04).
     *
     * @param  list<string>  $by
     */
    public function permit(Metric $metric, array $by, ReportFilters $filters, ReportViewer $viewer): void
    {
        if ($metric->live()) {
            throw MetricRefused::live($metric->key);
        }
        if ($viewer->scope === 'None') {
            throw MetricRefused::scope();
        }
        foreach ([...$by, ...array_keys($filters->chosen)] as $dimension) {
            if (! str_starts_with($dimension, '@') && ! $metric->allows($dimension) && ! ($dimension === 'currency' && $metric->unit === 'money')) {
                throw MetricRefused::dimension($metric->key, $dimension);
            }
        }
        $self = $filters->chosen['agent'] ?? [];
        $onlySelf = $viewer->scope === 'Own' && ($self === [] || $self === [$viewer->userId]);
        if (! $viewer->seesPeople && ! $onlySelf && ($metric->privacy === 'per_agent' || in_array('agent', $by, true) || $self !== [])) {
            throw MetricRefused::people($metric->key);
        }
        if (! $viewer->seesAll() && in_array('company_wide', $metric->notes, true)) {
            throw MetricRefused::company($metric->key);
        }
    }

    /**
     * @param  list<string>  $by
     * @return list<MetricRow>
     */
    private function rows(string $key, ReportRange $range, ?string $grain, array $by, ReportFilters $filters, ReportViewer $viewer): array
    {
        $metric = $this->registry->get($key);
        $this->permit($metric, $by, $filters, $viewer);

        if ($metric->kind === 'load' || $metric->kind === 'balance') {
            return $this->people($metric, $range, $grain, $by, $filters, $viewer);
        }
        if ($metric->of->op === 'running') {
            return $this->running($metric->of, $range, $grain, $by, $filters, $viewer);
        }

        $of = $this->measure($metric->of, $range, $grain, $by, $filters, $viewer);
        $per = $metric->per === null ? [] : $this->measure($metric->per, $range, $grain, $by, $filters, $viewer);
        $out = [];
        foreach (array_keys($of + $per) as $id) {
            $a = $of[$id] ?? null;
            $b = $per[$id] ?? null;
            $some = $a ?? $b;
            if ($some === null) {
                continue;
            }
            [$value, $n] = $this->combine($metric, $a, $b, $range, $grain, $some->at);
            $out[] = new MetricRow($some->group, $value, $n, $metric->per === null ? null : ($a->value ?? 0.0), $metric->per === null ? null : ($b->value ?? 0.0), $some->at);
        }

        return $out;
    }

    /** @return array{?float, int} the value and how many things it rests on */
    private function combine(Metric $metric, ?MetricRow $of, ?MetricRow $per, ReportRange $range, ?string $grain, ?string $at): array
    {
        $a = $of->value ?? 0.0;
        $b = $per->value ?? 0.0;

        return match ($metric->kind) {
            'rate' => [$b > 0 ? $a / $b * 100 : null, (int) ($per->n ?? 0)],
            'share' => [$a + $b > 0 ? $a / ($a + $b) * 100 : null, (int) ($a + $b)],
            'rest' => [$b > 0 ? 100 - $a / $b * 100 : null, (int) ($per->n ?? 0)],
            'ratio' => [$b > 0 ? $a / $b : null, (int) ($per->n ?? 0)],
            'per_hour' => [$b > 0 ? $a / ($b / 3600) : null, (int) $a],
            'per_day' => [$a / $this->passed($range, $grain, $at, 86_400), $of->n ?? 0],
            'pace' => [$a / $this->passed($range, $grain, $at, 3_600), $of->n ?? 0],
            default => [$of?->value, $of->n ?? 0],
        };
    }

    /** How many days or hours of the stretch have passed: a running day is not divided by a whole one. */
    private function passed(ReportRange $range, ?string $grain, ?string $at, int $unit): float
    {
        $start = $at === null ? $range->start : new DateTimeImmutable($at);
        $end = $at === null ? $range->end : min($range->end, $start->setTimezone($range->zone)->modify(match ($grain) {
            'hour' => '+1 hour', 'week' => '+7 days', 'month' => '+1 month', default => '+1 day'
        }));
        $end = min($end, $this->now());

        return max(1.0, ceil(max(0, $end->getTimestamp() - $start->getTimestamp()) / $unit));
    }

    /**
     * @param  list<string>  $by
     * @return array<string, MetricRow> by group and bucket
     */
    private function measure(Measure $measure, ReportRange $range, ?string $grain, array $by, ReportFilters $filters, ReportViewer $viewer): array
    {
        $segments = Segments::cover($range->start, $range->end, $grain ?? 'total', $this->monthsUntil());
        $spread = in_array($measure->op, ['median', 'p90'], true);
        $groups = $this->groups($by, $grain, $range->zone, $viewer);

        $inner = new Sql;
        if ($spread) {
            // Every single value with how often it occurred: the median of any range is the real one (P15-3).
            $inner->add('SELECT ')->append($groups['select'])->add('d.key::numeric AS v, sum(d.value::bigint) AS c FROM reports_aggregates a CROSS JOIN LATERAL jsonb_each_text(a.dist) d')->append($groups['join']);
        } else {
            $inner->add('SELECT ')->append($groups['select'])->add('sum(a.n) AS n, sum(a.total) AS total, max(a.highest) AS highest FROM reports_aggregates a')->append($groups['join']);
        }
        $inner->append($this->where($measure, $segments, $filters, $viewer));
        $names = $groups['names'];

        if ($spread) {
            $inner->add(' GROUP BY '.implode(', ', [...$names, 'v']));
            $part = $names === [] ? '' : 'PARTITION BY '.implode(', ', $names);
            $select = $names === [] ? '' : implode(', ', $names).', ';
            $group = $names === [] ? '' : ' GROUP BY '.implode(', ', $names);
            // median: the middle value, or the mean of the two middle ones · p90: the nearest rank
            $pick = $measure->op === 'median'
                ? '(min(v) FILTER (WHERE upto >= (n + 1) / 2) + min(v) FILTER (WHERE upto >= n / 2 + 1)) / 2.0'
                : 'min(v) FILTER (WHERE upto >= ceil(n * 0.9))';
            $sql = (new Sql)->add("SELECT {$select}max(n) AS n, {$pick} AS value FROM (SELECT q.*, (sum(c) OVER ({$part} ORDER BY v))::bigint AS upto, (sum(c) OVER ({$part}))::bigint AS n FROM (")
                ->append($inner)->add(') q) r'.$group);
        } else {
            $value = match ($measure->op) {
                'sum' => 'total', 'avg' => 'total / nullif(n, 0)', 'max' => 'highest', default => 'n'
            };
            $inner->add($names === [] ? '' : ' GROUP BY '.implode(', ', $names));
            $sql = (new Sql)->add('SELECT q.*, '.$value.' AS value FROM (')->append($inner)->add(') q');
        }

        return $this->read($sql, $by, $grain, $range->zone);
    }

    /**
     * Open work at the end of each bucket (or of the range): everything that ever came in minus everything that left, up to
     * that instant. The store keeps both sides for ever, so it is a sum of stored rows like any other number.
     *
     * @param  list<string>  $by
     * @return list<MetricRow>
     */
    private function running(Measure $measure, ReportRange $range, ?string $grain, array $by, ReportFilters $filters, ReportViewer $viewer, bool $withZero = false): array
    {
        $sum = new Measure($measure->fact, 'sum', $measure->where);
        $begin = new DateTimeImmutable('2020-01-01 00:00:00', $range->zone);
        $until = $grain === null ? $range->end : $range->start;
        $groups = $this->groups($by, null, $range->zone, $viewer);
        $sql = (new Sql)->add('SELECT ')->append($groups['select'])->add('sum(a.total) AS n, sum(a.total) AS value FROM reports_aggregates a')->append($groups['join'])
            ->append($this->where($sum, Segments::cover($begin, $until, 'total', $this->monthsUntil()), $filters, $viewer))
            ->add($groups['names'] === [] ? '' : ' GROUP BY '.implode(', ', $groups['names']));
        $base = $this->read($sql, $by, null, $range->zone);
        if ($grain === null) {
            return array_values(array_filter($base, static fn (MetricRow $row): bool => $withZero || $by === [] || ($row->value ?? 0.0) > 0));
        }

        $changes = $this->measure($sum, $range, $grain, $by, $filters, $viewer);
        $level = [];
        foreach ($base as $row) {
            $level[json_encode($row->group)] = $row->value ?? 0.0;
        }
        $out = [];
        $now = $this->now();
        $byBucket = [];
        foreach ($changes as $row) {
            $byBucket[(string) $row->at][] = $row;
        }
        foreach ($range->buckets($grain) as $bucket) {
            if ($bucket > $now) {
                break;
            }
            $at = $bucket->format(DateTimeInterface::ATOM);
            foreach ($byBucket[$at] ?? [] as $row) {
                $id = json_encode($row->group);
                $level[$id] = ($level[$id] ?? 0.0) + ($row->value ?? 0.0);
            }
            foreach ($level as $id => $value) {
                /** @var array<string, string|null> $group */
                $group = json_decode((string) $id, true);
                $out[] = new MetricRow($group, $value, (int) $value, at: $at);
            }
        }

        return $out;
    }

    /**
     * Utilisation and balance (P15-11): both are made of "open tickets per person" at the end of the stretch. The people are
     * used to calculate and are never in the answer, so no right over people's figures is needed.
     *
     * @param  list<string>  $by
     * @return list<MetricRow>
     */
    private function people(Metric $metric, ReportRange $range, ?string $grain, array $by, ReportFilters $filters, ReportViewer $viewer): array
    {
        $capacity = $this->capacities();
        $groups = [];
        foreach ($this->running($metric->of, $range, $grain, [...$by, 'agent'], $filters, $viewer, withZero: true) as $row) {
            $agent = $row->group['agent'] ?? null;
            // Whoever holds something counts, and whoever could: a member of a queue who has no ticket open has room. Without
            // them a quiet hour would look as full as a busy one, and the line another number than its card.
            if ($agent === null || (($row->value ?? 0.0) <= 0 && ! isset($capacity[$agent]))) {
                continue;
            }
            $group = array_diff_key($row->group, ['agent' => 1]);
            $id = json_encode([$group, $row->at]);
            $groups[$id] ??= ['group' => $group, 'at' => $row->at, 'open' => [], 'room' => 0];
            if (($row->value ?? 0.0) > 0) {
                $groups[$id]['open'][] = $row->value ?? 0.0;
            }
            $groups[$id]['room'] += $capacity[$agent] ?? $capacity[''];
        }
        $out = [];
        foreach ($groups as $one) {
            $open = $one['open'];
            $sum = array_sum($open);
            $value = $metric->kind === 'load'
                ? $sum / max(1, $one['room']) * 100
                : (count($open) > 1 ? max($open) / min($open) : null);
            // The two sides are what their names say: tickets and room, or the fullest and the emptiest desk.
            [$of, $per] = $metric->kind === 'load' || $open === [] ? [(float) $sum, (float) $one['room']] : [max($open), min($open)];
            $out[] = new MetricRow($one['group'], $value, (int) $sum, $of, $per, $one['at']);
        }

        return $out;
    }

    /**
     * How many tickets each person may hold today (Doc 11 FR-03): their own number, else the largest of their queues, else
     * the company's. The key '' is the company's own.
     *
     * @return array<string, int>
     */
    private function capacities(): array
    {
        $company = $this->settings->get('routing.capacity.default');
        $out = ['' => is_int($company) && $company > 0 ? $company : 5];
        /** @var object{user_id: string, capacity: int|string} $row */
        foreach (DB::select('SELECT m.user_id, max(coalesce(o.capacity, q.capacity_per_agent, ?)) AS capacity FROM queue_members m JOIN queues q ON q.id = m.queue_id
                 LEFT JOIN user_routing_capacity o ON o.user_id = m.user_id WHERE m.tenant_id = ? AND m.ended_at IS NULL GROUP BY m.user_id', [$out[''], $this->context->tenantId()]) as $row) {
            $out[$row->user_id] = max(1, (int) $row->capacity);
        }

        return $out;
    }

    /** @param list<array{grain: string, from: string, until: string}> $segments */
    private function where(Measure $measure, array $segments, ReportFilters $filters, ReportViewer $viewer): Sql
    {
        $sql = (new Sql)->add(' WHERE a.tenant_id = ? AND a.metric = ?', $this->context->tenantId(), $measure->fact);
        if ($segments === []) {
            return $sql->add(' AND false');
        }
        $sql->add(' AND (');
        foreach ($segments as $i => $segment) {
            $sql->add(($i > 0 ? ' OR ' : '').'(a.grain = ? AND a.bucket >= ?::timestamptz AND a.bucket < ?::timestamptz)', $segment['grain'], $segment['from'], $segment['until']);
        }
        $sql->add(')');
        foreach ($measure->where as $name => $wanted) {
            $values = array_map(static fn (string|int|bool $value): string => is_bool($value) ? ($value ? 'true' : 'false') : (string) $value, is_array($wanted) ? $wanted : [$wanted]);
            $sql->append(self::matches($name, $values));
        }
        foreach ($filters->chosen as $name => $values) {
            if ($name === 'currency' && ! in_array($measure->fact, Dimensions::MONEY, true)) {
                continue; // the resolutions a cost is divided by have no currency
            }
            $sql->append(self::matches($name, $values));
        }

        return $sql->append(self::scope($viewer));
    }

    /** SEC-01: the scope of Doc 03 as a condition. The list behind a number uses the very same one (DrillDown). */
    public static function scope(ReportViewer $viewer, string $as = 'a'): Sql
    {
        $sql = new Sql;
        match ($viewer->scope) {
            'All' => $sql,
            'Own' => $sql->add(" AND {$as}.agent_id = ?::uuid", $viewer->userId),
            'Dept' => $viewer->departmentIds === [] ? $sql->add(' AND false') : $sql->add(" AND {$as}.department_id = ANY(?::uuid[])", Cast::toPgArray($viewer->departmentIds)),
            // the work of the team's people at that time, and what waits in the team's queues without anybody (A-50)
            'Team' => $sql->add(" AND ({$as}.team_ids && ?::uuid[] OR (cardinality({$as}.team_ids) = 0 AND {$as}.department_id = ANY(?::uuid[])))", Cast::toPgArray($viewer->teamIds), Cast::toPgArray($viewer->departmentIds)),
            default => $sql->add(' AND false'),
        };
        if (! $viewer->seesRg) {
            $sql->add(" AND NOT {$as}.rg");
        }

        return $viewer->within === null ? $sql : $sql->append(self::scope($viewer->within, $as));
    }

    /** @param list<string> $values */
    public static function matches(string $name, array $values, string $as = 'a'): Sql
    {
        if (in_array('—', $values, true)) {
            return new Sql(' AND false');
        }
        $column = Dimensions::COLUMNS[$name] ?? null;
        if (in_array(ReportFilters::NONE, $values, true)) {
            $sql = new Sql(' AND (');
            match (true) {
                $column === null => $sql->add("{$as}.dims->>? IS NULL", $name),
                in_array($column, ['team_ids', 'tags'], true) => $sql->add("cardinality({$as}.{$column}) = 0"),
                default => $sql->add("{$as}.{$column} IS NULL"),
            };
            $others = array_values(array_diff($values, [ReportFilters::NONE]));

            return $others === [] ? $sql->add(')') : $sql->add(' OR (true')->append(self::matches($name, $others, $as))->add('))');
        }
        if ($name === 'opened' && preg_grep('/\.\./', $values) !== []) { // "from..to", both days included: a step of the age of open work
            $sql = new Sql(' AND (false');
            foreach ($values as $value) {
                [$from, $to] = [...explode('..', $value, 2), $value];
                $sql->add(" OR ({$as}.dims->>'opened' >= ? AND {$as}.dims->>'opened' <= ?)", $from, $to);
            }

            return $sql->add(')');
        }
        $list = Cast::toPgArray($values);

        return match (true) {
            $column === null => new Sql(" AND {$as}.dims->>? = ANY(?::text[])", [$name, $list]),
            $column === 'team_ids' => new Sql(" AND {$as}.team_ids && ?::uuid[]", [$list]),
            $column === 'tags' => new Sql(" AND {$as}.tags && ?::text[]", [$list]),
            str_ends_with($column, '_id') => new Sql(" AND {$as}.{$column} = ANY(?::uuid[])", [$list]),
            default => new Sql(" AND {$as}.{$column} = ANY(?::text[])", [$list]),
        };
    }

    /**
     * @param  list<string>  $by
     * @return array{select: Sql, join: Sql, names: list<string>}
     */
    private function groups(array $by, ?string $grain, DateTimeZone $zone, ReportViewer $viewer): array
    {
        $select = new Sql;
        $join = new Sql;
        $names = [];
        foreach ($by as $i => $dimension) {
            $column = Dimensions::COLUMNS[$dimension] ?? null;
            $name = 'g'.$i;
            if ($column === 'team_ids' && $viewer->scope === 'Team') {
                // Somebody may be in two teams. The other team has a number of its own, and this viewer would see a part of it.
                $join->add(" LEFT JOIN LATERAL (SELECT t.item FROM unnest(a.team_ids) t(item) WHERE t.item = ANY(?::uuid[])) u{$i} ON true", Cast::toPgArray($viewer->teamIds));
                $select->add("u{$i}.item::text AS {$name}, ");
            } elseif ($dimension === '@weekday' || $dimension === '@hour') {
                $select->add($dimension === '@weekday' ? 'extract(isodow from a.bucket AT TIME ZONE ?)::text' : 'extract(hour from a.bucket AT TIME ZONE ?)::text', $zone->getName())->add(" AS {$name}, ");
            } elseif ($column === 'team_ids' || $column === 'tags') {
                $join->add(" LEFT JOIN LATERAL unnest(a.{$column}) AS u{$i}(item) ON true");
                $select->add("u{$i}.item::text AS {$name}, ");
            } elseif ($column !== null) {
                $select->add("a.{$column}::text AS {$name}, ");
            } else {
                $select->add("a.dims->>? AS {$name}, ", $dimension);
            }
            $names[] = $name;
        }
        if ($grain !== null && ! in_array('@hour', $by, true)) {
            $select->add('extract(epoch from date_trunc(?, a.bucket, ?))::bigint AS t, ', $grain, $zone->getName());
            $names[] = 't';
        }

        return ['select' => $select, 'join' => $join, 'names' => $names];
    }

    /**
     * @param  list<string>  $by
     * @return array<string, MetricRow>
     */
    private function read(Sql $sql, array $by, ?string $grain, DateTimeZone $zone): array
    {
        $out = [];
        /** @var object $row */
        foreach (DB::select($sql->text, $sql->bindings) as $row) {
            $row = (array) $row;
            $n = Cast::int($row['n'] ?? null);
            $value = Cast::number($row['value'] ?? null);
            if ($n === 0 && $value === null) {
                continue; // a total over nothing: Postgres answers one empty row
            }
            $group = [];
            foreach ($by as $i => $dimension) {
                $group[ltrim($dimension, '@')] = Cast::str($row['g'.$i] ?? null);
            }
            $at = isset($row['t']) ? (new DateTimeImmutable('@'.Cast::int($row['t'])))->setTimezone($zone)->format(DateTimeInterface::ATOM) : null;
            $out[json_encode([$group, $at]) ?: ''] = new MetricRow($group, $value, $n, at: $at);
        }

        return $out;
    }

    private function zeroIsTrue(Metric $metric): bool
    {
        return in_array($metric->kind, ['value', 'per_day', 'pace'], true) && in_array($metric->of->op, ['count', 'sum'], true);
    }

    private function monthsUntil(): ?DateTimeImmutable
    {
        $until = Cast::str($this->state->get('months')['closed_until'] ?? null);

        return $until === null ? null : new DateTimeImmutable($until);
    }

    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('@'.intdiv($this->clock->nowUs(), 1_000_000));
    }
}
