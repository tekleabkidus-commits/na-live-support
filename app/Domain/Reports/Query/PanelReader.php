<?php

declare(strict_types=1);

namespace App\Domain\Reports\Query;

use App\Domain\Reports\Registry\Metric;
use App\Domain\Reports\Registry\MetricRegistry;
use App\Domain\Reports\Support\Cast;
use App\Support\Settings\SettingsRepository;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Turns one panel into what a screen, a file, a schedule or the API shows (US-01). All of them call this class and none
 * calculates anything after it; a panel that cannot be shown says why, and never shows a part of itself (FR-14).
 *
 * `state`: ok · empty (nothing in the range) · restricted (people's figures) · no_scope · company_only (a number of the whole
 * company, viewer sees a part) · unavailable (a filter this number cannot follow) · needs_update (T-07) · live (read it from the live
 * floor) · error (this one is broken, the others are not, FS-05).
 */
final class PanelReader
{
    /** The colours and shapes of a chart tell six things apart, not more (design rule, Batch 5). */
    public const SERIES = 6;

    private const ROWS = 100;

    /** How long open work has been open, in whole days: word, from, to (both included). */
    private const AGES = [['age_under_1', 0, 0], ['age_1_3', 1, 2], ['age_3_7', 3, 6], ['age_7_30', 7, 30], ['age_over_30', 31, null]];

    public function __construct(
        private readonly MetricRegistry $registry,
        private readonly MetricQuery $query,
        private readonly Names $names,
        private readonly FormulaCard $formula,
        private readonly SettingsRepository $settings,
    ) {}

    /** @return array<string, mixed> */
    public function read(PanelSpec $spec, ReportRange $range, ReportFilters $page, ReportViewer $viewer, string $language, ?string $compare = null): array
    {
        $base = ['type' => $spec->type, 'by' => $spec->by, 'title' => $spec->title, 'options' => (object) $spec->options];
        try {
            $faults = $spec->faults($this->registry);
            if (in_array(PanelSpec::BROKEN, array_column($faults, 'code'), true)) {
                return $base + ['state' => 'error', 'keys' => $spec->metrics]; // FS-05: this card, and no other
            }
            if ($faults !== []) {
                return $base + ['state' => 'needs_update', 'faults' => $this->explain($faults)];
            }
            if ($spec->live($this->registry)) {
                return $base + ['state' => 'live', 'tier' => 'realtime', 'metrics' => array_map(fn (Metric $metric): array => $this->head($metric, null, null), $spec->known($this->registry))];
            }
            $filters = $page->and($spec->filters);
            $grain = $range->grain();
            $before = $range->compared($compare ?? $spec->compare, $this->query->now());
            foreach ($spec->known($this->registry) as $metric) {
                $this->query->permit($metric, $spec->by, $filters, $viewer);
            }
            $data = match ($spec->type) {
                'kpi_card' => $this->cards($spec, $range, $before, $grain, $filters, $viewer),
                'line' => $this->line($spec, $range, $before, $grain, $filters, $viewer, $language),
                'heatmap' => $this->heatmap($spec, $range, $filters, $viewer),
                default => $this->rows($spec, $range, $before, $grain, $filters, $viewer, $language),
            };

            return $base + $data + ['state' => $data['empty'] === true ? 'empty' : 'ok', 'tier' => 'historical', 'grain' => $grain, 'range' => $range->toArray(), 'before' => $before?->toArray(), 'gone' => $this->goneFilters($filters, $viewer, $language)];
        } catch (MetricRefused $e) {
            // Which number is missing is said too: "cannot follow the filter" alone leaves the reader guessing.
            return $base + ['named' => $this->named($spec)] + match ($e->reason) {
                MetricRefused::PEOPLE => ['state' => 'restricted'],
                MetricRefused::SCOPE => ['state' => 'no_scope'],
                MetricRefused::COMPANY => ['state' => 'company_only'],
                default => ['state' => 'unavailable', 'dimension' => $e->detail],
            };
        } catch (Throwable $e) {
            Log::error('reports: a panel could not be calculated', ['metric' => 'reports.panel_failed', 'keys' => $spec->metrics, 'exception' => $e::class, 'error' => $e->getMessage()]);

            return $base + ['state' => 'error', 'keys' => $spec->metrics];
        }
    }

    /** @return list<string> the names of the numbers a panel shows, for the places where the numbers themselves are missing */
    public function named(PanelSpec $spec): array
    {
        return array_map($this->formula->label(...), $spec->known($this->registry));
    }

    /**
     * What a screen has to know about a number before any value: its words, unit and disclosure.
     *
     * @return array<string, mixed>
     */
    public function head(Metric $metric, ?ReportRange $range, ?ReportRange $before): array
    {
        return [
            'key' => $metric->key, 'label' => $this->formula->label($metric), 'full_label' => $this->formula->fullLabel($metric), 'unit' => $metric->unit, 'better' => $metric->better,
            'tier' => $metric->tier, 'aggregation' => $metric->aggregation, 'clock' => $metric->clock, 'spend' => $metric->spend, 'level' => $metric->of->op === 'running', 'formula' => $this->formula->of($metric, $range, $before),
        ];
    }

    /** @return array{metrics: list<array<string, mixed>>, empty: bool} */
    private function cards(PanelSpec $spec, ReportRange $range, ?ReportRange $before, string $grain, ReportFilters $filters, ReportViewer $viewer): array
    {
        $out = [];
        $empty = true;
        foreach ($spec->known($this->registry) as $metric) {
            [$mine, $money] = $this->currency($metric, $range, $filters, $viewer);
            $total = $this->query->total($metric->key, $range, $mine, $viewer);
            $then = $before === null ? null : $this->query->total($metric->key, $before, $mine, $viewer);
            $empty = $empty && $total->n === 0; // `empty` says that nothing happened; the value beside it may still be a true 0
            $out[] = $this->head($metric, $range, $before) + $money + [
                'total' => $this->cell($total), 'before' => $then === null ? null : $this->cell($then), 'delta' => $before === null ? null : $this->delta($metric, $total, $then),
                'spark' => $this->spark($metric, $range, $grain, $this->query->series($metric->key, $range, $grain, $mine, $viewer)),
            ];
        }

        return ['metrics' => $out, 'empty' => $empty];
    }

    /** @return array<string, mixed>&array{empty: bool} */
    private function line(PanelSpec $spec, ReportRange $range, ?ReportRange $before, string $grain, ReportFilters $filters, ReportViewer $viewer, string $language): array
    {
        $metrics = [];
        $series = [];
        $more = 0;
        $empty = true;
        // A number that is counted by the day has no hours, and the lines of one chart share one axis.
        if ($grain === 'hour' && array_filter($spec->known($this->registry), static fn (Metric $metric): bool => $metric->daily) !== []) {
            $grain = 'day';
        }
        foreach ($spec->known($this->registry) as $metric) {
            [$mine, $money] = $this->currency($metric, $range, $filters, $viewer);
            $total = $this->query->total($metric->key, $range, $mine, $viewer);
            $then = $before === null ? null : $this->query->total($metric->key, $before, $mine, $viewer);
            $metrics[] = $this->head($metric, $range, $before) + $money + ['total' => $this->cell($total), 'before' => $then === null ? null : $this->cell($then), 'delta' => $before === null ? null : $this->delta($metric, $total, $then)];
            $empty = $empty && $total->n === 0;

            if ($spec->by === []) {
                $series[] = $this->serie($metric, $this->query->series($metric->key, $range, $grain, $mine, $viewer), ['id' => $metric->key, 'label' => $this->formula->fullLabel($metric)]);
                if ($before !== null) {
                    $series[] = $this->serie($metric, $this->query->series($metric->key, $before, $grain, $mine, $viewer), ['id' => $metric->key.'|before', 'label' => $this->formula->fullLabel($metric), 'earlier' => true]);
                }

                continue;
            }
            [$dimension] = $spec->by;
            $groups = $this->query->breakdown($metric->key, $range, [$dimension], $mine, $viewer);
            $names = $this->names->of($dimension, array_map(static fn (MetricRow $row): ?string => $row->group[$dimension] ?? null, $groups), $viewer, $language);
            $more = max($more, count($groups) - self::SERIES);
            $lines = $this->query->seriesBy($metric->key, $range, $grain, $dimension, $mine, $viewer);
            foreach (array_slice($groups, 0, self::SERIES) as $group) {
                $id = $group->group[$dimension] ?? null;
                $series[] = $this->serie($metric, $lines[$id ?? ''] ?? [], ['id' => $id ?? ReportFilters::NONE, 'group' => $id ?? ReportFilters::NONE] + $names[$id ?? '']);
            }
        }

        return ['metrics' => $metrics, 'grain' => $grain, 'buckets' => $this->buckets($range, $grain), 'series' => $series, 'more' => max(0, $more), 'empty' => $empty];
    }

    /** @return array<string, mixed>&array{empty: bool} */
    private function rows(PanelSpec $spec, ReportRange $range, ?ReportRange $before, string $grain, ReportFilters $filters, ReportViewer $viewer, string $language): array
    {
        $metrics = [];
        /** @var array<string, array{group: array<string, string|null>, cells: array<string, array<string, mixed>>}> $rows */
        $rows = [];
        $empty = true;
        foreach ($spec->known($this->registry) as $metric) {
            [$mine, $money] = $this->currency($metric, $range, $filters, $viewer);
            $total = $this->query->total($metric->key, $range, $mine, $viewer);
            $then = $before === null ? null : $this->query->total($metric->key, $before, $mine, $viewer);
            $metrics[] = $this->head($metric, $range, $before) + $money + ['total' => $this->cell($total), 'before' => $then === null ? null : $this->cell($then), 'delta' => $before === null ? null : $this->delta($metric, $total, $then)];
            $empty = $empty && $total->n === 0;
            $earlier = [];
            foreach ($before === null ? [] : $this->groups($metric, $spec, $before, $mine, $viewer) as $row) {
                $earlier[$this->id($row->group)] = $row;
            }
            foreach ($this->groups($metric, $spec, $range, $mine, $viewer) as $row) {
                $id = $this->id($row->group);
                $rows[$id] ??= ['group' => $row->group, 'cells' => []];
                $rows[$id]['cells'][$metric->key] = $this->cell($row) + ['delta' => $before === null ? null : $this->delta($metric, $row, $earlier[$id] ?? null)];
            }
        }

        $labels = [];
        foreach ($spec->by as $dimension) {
            $labels[$dimension] = $this->names->of($dimension, array_values(array_map(static fn (array $row): ?string => $row['group'][$dimension] ?? null, $rows)), $viewer, $language);
        }
        $aged = $spec->by === ['opened'];
        $lead = in_array($spec->options['sort'] ?? null, $spec->metrics, true) ? $spec->options['sort'] : ($spec->metrics[0] ?? '');
        $rows = array_map(fn (array $row): array => [
            'group' => $aged ? [$this->age((int) ($row['group']['opened'] ?? 0), $range)] : array_map(static fn (string $dimension): array => ['dimension' => $dimension, 'id' => $row['group'][$dimension] ?? null] + $labels[$dimension][$row['group'][$dimension] ?? ''], $spec->by),
            'cells' => $row['cells'],
        ], array_values($rows));
        // Largest first; the same value by the written name, so the third place is the third place tomorrow too (EC-12).
        usort($rows, static function (array $a, array $b) use ($lead, $aged): int {
            if ($aged) {
                return 0; // an age has an order of its own, the youngest first
            }
            $x = $a['cells'][$lead]['value'] ?? null;
            $y = $b['cells'][$lead]['value'] ?? null;

            return (is_float($y) ? $y : -INF) <=> (is_float($x) ? $x : -INF) ?: strcoll(implode(' ', array_column($a['group'], 'label')), implode(' ', array_column($b['group'], 'label')));
        });
        $limit = $spec->options['limit'] ?? self::ROWS;
        $rest = null;
        if ($spec->type === 'pie') {
            [$rows, $rest] = $this->shares($rows, $lead);
        }
        $shown = array_slice($rows, 0, $limit);
        if ($spec->type === 'leaderboard' && $shown !== []) {
            $metric = $this->registry->get($lead);
            $lines = $this->query->seriesBy($lead, $range, $grain, $spec->by[0], $this->currency($metric, $range, $filters, $viewer)[0], $viewer);
            foreach ($shown as $i => $row) {
                $shown[$i]['spark'] = $this->spark($metric, $range, $grain, $lines[Cast::str($row['group'][0]['id'] ?? null) ?? ''] ?? []);
            }
        }

        return ($rest === null ? [] : ['rest' => $rest]) + ['metrics' => $metrics, 'sorted_by' => $lead, 'rows' => $shown, 'count' => count($rows), 'more' => max(0, count($rows) - $limit), 'empty' => $empty];
    }

    /**
     * The rows of a table or chart. The age of open work is stored by the day a ticket was opened and shown in five steps,
     * all of them, so an old rest is never cut off behind a hundred younger days.
     *
     * @return list<MetricRow>
     */
    private function groups(Metric $metric, PanelSpec $spec, ReportRange $range, ReportFilters $filters, ReportViewer $viewer): array
    {
        if ($spec->by !== ['opened']) {
            return $this->query->breakdown($metric->key, $range, $spec->by, $filters, $viewer);
        }
        $rows = $this->query->breakdown($metric->key, $range, ['opened'], $filters, $viewer, PHP_INT_MAX);
        if ($rows === []) {
            return [];
        }
        $sums = array_fill(0, count(self::AGES), 0.0);
        foreach ($rows as $row) {
            $day = $row->group['opened'] ?? '';
            foreach (array_keys(self::AGES) as $step) {
                [$from, $to] = $this->opened($step, $range);
                if ($day >= $from && $day <= $to) {
                    $sums[$step] += $row->value ?? 0.0;
                }
            }
        }

        return array_map(static fn (int $step): MetricRow => new MetricRow(['opened' => (string) $step], $sums[$step], (int) $sums[$step]), array_keys($sums));
    }

    /** @return array{0: string, 1: string} the first and the last day on which a ticket of this age was opened */
    private function opened(int $step, ReportRange $range): array
    {
        [, $youngest, $oldest] = self::AGES[$step];
        $day = new \DateTimeImmutable($range->lastDay());

        return [$oldest === null ? '0001-01-01' : $day->modify("-{$oldest} days")->format('Y-m-d'), $day->modify("-{$youngest} days")->format('Y-m-d')];
    }

    /** @return array{dimension: string, id: string, label: string, deleted: bool} */
    private function age(int $step, ReportRange $range): array
    {
        $label = __('reports_charts.'.self::AGES[$step][0]);

        return ['dimension' => 'opened', 'id' => implode('..', $this->opened($step, $range)), 'label' => is_string($label) ? $label : '', 'deleted' => false];
    }

    /**
     * What part of the ring each row is, and what the parts too small to draw come to.
     *
     * @param  list<array{group: list<array<string, mixed>>, cells: array<string, array<string, mixed>>}>  $rows
     * @return array{0: list<array{group: list<array<string, mixed>>, cells: array<string, array<string, mixed>>}>, 1: array<string, mixed>|null}
     */
    private function shares(array $rows, string $key): array
    {
        $values = array_map(static fn (array $row): float => max(0.0, Cast::number($row['cells'][$key]['value'] ?? null) ?? 0.0), $rows);
        $whole = array_sum($values);
        if ($whole <= 0) {
            return [$rows, null];
        }
        foreach ($values as $i => $value) {
            if (isset($rows[$i]['cells'][$key])) {
                $rows[$i]['cells'][$key]['share'] = $value / $whole * 100;
            }
        }
        $rest = array_sum(array_slice($values, self::SERIES));

        return [$rows, count($values) <= self::SERIES ? null : ['value' => $rest, 'n' => (int) $rest, 'of' => null, 'per' => null, 'share' => $rest / $whole * 100]];
    }

    /** @return array<string, mixed>&array{empty: bool} */
    private function heatmap(PanelSpec $spec, ReportRange $range, ReportFilters $filters, ReportViewer $viewer): array
    {
        $metric = $this->registry->get($spec->metrics[0]);
        [$mine, $money] = $this->currency($metric, $range, $filters, $viewer);
        $total = $this->query->total($metric->key, $range, $mine, $viewer);
        $cells = [];
        foreach ($this->query->heatmap($metric->key, $range, $mine, $viewer) as $row) {
            $cells[] = ['weekday' => (int) ($row->group['weekday'] ?? 0), 'hour' => (int) ($row->group['hour'] ?? 0), 'value' => $row->value, 'n' => $row->n];
        }

        return ['metrics' => [$this->head($metric, $range, null) + $money + ['total' => $this->cell($total)]], 'cells' => $cells, 'empty' => $total->n === 0];
    }

    /**
     * @param  list<MetricRow>  $rows
     * @param  array<string, mixed>  $who
     * @return array<string, mixed>
     */
    private function serie(Metric $metric, array $rows, array $who): array
    {
        return $who + ['metric' => $metric->key, 'values' => array_map(static fn (MetricRow $row): ?float => $row->value, $rows), 'counts' => array_map(static fn (MetricRow $row): int => $row->n, $rows)];
    }

    /**
     * The time axis. On the day the clock goes back an hour comes twice: each is written with its letter (EC-01).
     *
     * The bucket that is still running says so: a day of three hours must not be read as a bad day.
     *
     * @return list<array{at: string, twice?: string, partial?: true}>
     */
    private function buckets(ReportRange $range, string $grain): array
    {
        $all = $range->buckets($grain);
        $partial = $this->partial($all, $range);
        $seen = array_count_values(array_map(static fn (\DateTimeImmutable $at): string => $at->format('Y-m-d H'), $all));
        $given = [];
        $out = [];
        foreach ($all as $i => $at) {
            $local = $at->format('Y-m-d H');
            $text = $at->format(\DateTimeInterface::ATOM);
            $still = $i === $partial ? ['partial' => true] : [];
            if ($grain === 'hour' && $seen[$local] > 1) {
                $out[] = ['at' => $text, 'twice' => isset($given[$local]) ? 'b' : 'a'] + $still;
                $given[$local] = true;
            } else {
                $out[] = ['at' => $text] + $still;
            }
        }

        return $out;
    }

    /** @param list<\DateTimeImmutable> $buckets */
    private function partial(array $buckets, ReportRange $range): ?int
    {
        $now = $this->query->now();
        foreach ($buckets as $i => $at) {
            if ($at <= $now && $now < ($buckets[$i + 1] ?? $range->end)) {
                return $i;
            }
        }

        return null;
    }

    /**
     * The small line without axis or words: the running day is left out, because nothing there could say that it is not over.
     *
     * @param  list<MetricRow>  $rows
     * @return list<array{at: ?string, value: ?float}>
     */
    private function spark(Metric $metric, ReportRange $range, string $grain, array $rows): array
    {
        $partial = $metric->of->op === 'running' ? null : $this->partial($range->buckets($metric->daily && $grain === 'hour' ? 'day' : $grain), $range);
        if ($partial !== null && $partial >= 2) {
            $rows = array_slice($rows, 0, $partial);
        }

        return array_map(static fn (MetricRow $row): array => ['at' => $row->at, 'value' => $row->value], $rows);
    }

    /** @return array{value: ?float, n: int, of: ?float, per: ?float} */
    private function cell(MetricRow $row): array
    {
        return ['value' => $row->value, 'n' => $row->n, 'of' => $row->of, 'per' => $row->per];
    }

    /**
     * The difference to the earlier period. A percentage moves in points, everything else in per cent; from nothing there is
     * no per cent, so it says "new".
     *
     * @return array{kind: 'percent'|'points'|'new'|'none', value: ?float, direction: 'up'|'down'|'flat', tone: 'good'|'bad'|'neutral'}|null
     */
    private function delta(Metric $metric, MetricRow $now, ?MetricRow $then): ?array
    {
        if ($then === null && $now->value === null) {
            return null;
        }
        if ($now->value === null || $then === null || $then->value === null) {
            return ['kind' => $now->value === null ? 'none' : 'new', 'value' => null, 'direction' => 'flat', 'tone' => 'neutral'];
        }
        $change = $now->value - $then->value;
        if ($metric->unit === 'percent') {
            $kind = 'points';
            $value = round($change, 1);
        } elseif ($then->value === 0.0) {
            return ['kind' => $change === 0.0 ? 'percent' : 'new', 'value' => $change === 0.0 ? 0.0 : null, 'direction' => $change <=> 0.0 ? ($change > 0 ? 'up' : 'down') : 'flat', 'tone' => 'neutral'];
        } else {
            $kind = 'percent';
            $value = round($change / abs($then->value) * 100, 1);
        }
        $direction = $value > 0 ? 'up' : ($value < 0 ? 'down' : 'flat');

        return ['kind' => $kind, 'value' => $value, 'direction' => $direction, 'tone' => $direction === 'flat' || $metric->better === 'none' ? 'neutral' : ($direction === $metric->better ? 'good' : 'bad')];
    }

    /**
     * Money is counted in one currency at a time: the company's own where there is any, else the largest. The others are named beside it.
     *
     * @return array{0: ReportFilters, 1: array<string, mixed>}
     */
    private function currency(Metric $metric, ReportRange $range, ReportFilters $filters, ReportViewer $viewer): array
    {
        if ($metric->unit !== 'money') {
            return [$filters, []];
        }
        $home = $this->settings->get('tenant.currency');
        $home = is_string($home) ? $home : 'ETB';
        if (isset($filters->chosen['currency'])) {
            return [$filters, ['currency' => $filters->chosen['currency'][0] ?? $home, 'other_currencies' => []]];
        }
        $found = [];
        foreach ($this->query->spent($metric, $range, $filters, $viewer) as $row) {
            if (($row->group['currency'] ?? null) !== null && ($row->value ?? 0.0) > 0) {
                $found[$row->group['currency']] = $row->value ?? 0.0;
            }
        }
        arsort($found);
        $chosen = isset($found[$home]) || $found === [] ? $home : (string) array_key_first($found);
        $other = [];
        foreach ($found as $currency => $amount) {
            if ($currency !== $chosen) {
                $other[] = ['currency' => (string) $currency, 'amount' => $amount];
            }
        }

        return [$filters->and(ReportFilters::from(['currency' => [$chosen]])), ['currency' => $chosen, 'other_currencies' => $other]];
    }

    /**
     * Filters that name something which was deleted since: said beside the empty result (EC-11).
     *
     * @return list<array{dimension: string, label: string}>
     */
    private function goneFilters(ReportFilters $filters, ReportViewer $viewer, string $language): array
    {
        $out = [];
        foreach ($filters->chosen as $dimension => $values) {
            if (! PanelSpec::named($dimension)) {
                continue;
            }
            foreach ($this->names->chosen($dimension, array_values(array_filter($values, static fn (string $value): bool => $value !== '—')), $viewer, $language) as $name) {
                if ($name['deleted']) {
                    $out[] = ['dimension' => $dimension, 'label' => $name['label']];
                }
            }
        }

        return $out;
    }

    /**
     * @param  list<array{code: string, metric?: string, dimension?: string, needs?: list<string>}>  $faults
     * @return list<array<string, mixed>>
     */
    public function explain(array $faults): array
    {
        return array_map(function (array $fault): array {
            $label = fn (string $key): string => ($metric = $this->registry->find($key)) === null ? $key : $this->formula->fullLabel($metric);
            $text = __('reports.fault.'.$fault['code'], [
                'metric' => isset($fault['metric']) ? $label($fault['metric']) : '',
                'dimension' => isset($fault['dimension']) ? (string) __('reports.dimension.'.$fault['dimension']) : '',
                'needs' => implode(', ', array_map($label, $fault['needs'] ?? [])),
            ]);

            return $fault + ['text' => is_string($text) ? $text : $fault['code']];
        }, $faults);
    }

    /** @param array<string, string|null> $group */
    private function id(array $group): string
    {
        return json_encode($group, JSON_THROW_ON_ERROR);
    }
}
