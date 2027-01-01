<?php

declare(strict_types=1);

namespace App\Domain\Reports\Dashboards;

use App\Domain\Reports\Query\PanelSpec;
use App\Domain\Reports\Query\ReportFilters;
use App\Domain\Reports\Query\ReportViewer;
use App\Domain\Reports\Registry\Dimensions;
use App\Domain\Reports\Registry\Metric;
use App\Domain\Reports\Registry\MetricRegistry;

/**
 * FR-13: what the inspector may offer for a widget as it stands. Every candidate is put into the widget and shown to
 * PanelSpec::faults; what comes back without a fault is offered, the rest is absent. So the builder has no rule of its own,
 * and a new rule of the registry takes effect here by itself (B5-H03, B5-H04).
 */
final class BoardOffers
{
    /** A filter's dimension is judged with this value; no real one has it. */
    private const ANY = '00000000-0000-0000-0000-000000000000';

    public function __construct(private readonly MetricRegistry $registry) {}

    /**
     * A widget made sound after a change: companions stand beside the number that needs them (BR-05), a breakdown or filter
     * the numbers cannot follow is taken off, and a type that needs a breakdown gets the first one that fits.
     */
    public function settle(PanelSpec $spec, ReportViewer $viewer): PanelSpec
    {
        $metrics = $this->known($spec->metrics);
        if ($metrics === [] || ! isset(PanelSpec::TYPES[$spec->type])) {
            return $spec;
        }
        $keys = $this->withCompanions($metrics);
        [$least, $most] = PanelSpec::TYPES[$spec->type]['by'];
        $by = array_slice(array_values(array_filter($spec->by, fn (string $dimension): bool => $this->follow($keys, $dimension))), 0, $most);
        $filters = array_filter($spec->filters->chosen, fn (string $dimension): bool => $this->follow($keys, $dimension), ARRAY_FILTER_USE_KEY);
        if ($spec->type === 'leaderboard' && $this->sound($spec, $keys, $by, $filters) === false) {
            $by = [];
        }
        if (count($by) < $least) {
            foreach ($this->starts($spec->type, $metrics[0], $viewer) as $dimension) {
                if ($this->sound($spec, $keys, [$dimension], $filters)) {
                    $by = [$dimension];
                    break;
                }
            }
        }

        return $this->with($spec, $keys, $by, $filters);
    }

    /**
     * @return array{first: list<array{key: string, base: string}>, more: list<array{key: string, base: string}>, ways: list<array{key: string, how: string}>, by: list<string>, then_by: list<string>, no_by: bool, filters: list<string>, removable: list<string>, compares: bool, better: string}
     */
    public function for(PanelSpec $spec, ReportViewer $viewer): array
    {
        $first = [];
        $more = [];
        $now = $spec->faults($this->registry) === [];
        foreach ($this->registry->working() as $metric) {
            if (! $this->mayUse($metric, $viewer)) {
                continue;
            }
            $entry = ['key' => $metric->key, 'base' => $metric->base];
            if ($this->canLead($spec, $metric, $viewer)) {
                $first[] = $entry;
            }
            if ($now && $spec->metrics !== [] && ! in_array($metric->key, $spec->metrics, true) && $this->sound($spec, [...$spec->metrics, $metric->key, ...$metric->companions])) {
                $more[] = $entry;
            }
        }
        $dimensions = array_values(array_filter([...array_keys(Dimensions::COLUMNS), ...array_keys(Dimensions::FAMILY)], static fn (string $dimension): bool => $dimension !== 'agent' || $viewer->seesPeople));
        $metrics = $this->known($spec->metrics);

        return [
            'first' => $first,
            'more' => $more,
            'ways' => $metrics === [] ? [] : $this->ways($spec, $metrics[0]),
            'by' => array_values(array_filter($dimensions, fn (string $dimension): bool => $this->sound($spec, by: [$dimension]))),
            'then_by' => $spec->by === [] ? [] : array_values(array_filter($dimensions, fn (string $dimension): bool => $dimension !== $spec->by[0] && $this->sound($spec, by: [$spec->by[0], $dimension]))),
            'no_by' => $this->sound($spec, by: []),
            'filters' => array_values(array_filter($dimensions, fn (string $dimension): bool => $spec->metrics !== [] && $this->sound($spec, filters: [$dimension => [self::ANY]] + $spec->filters->chosen))),
            'removable' => array_values(array_filter($spec->metrics, fn (string $key): bool => count($spec->metrics) > 1 && $this->sound($spec, array_values(array_diff($spec->metrics, [$key]))))),
            'compares' => ! $spec->live($this->registry) && $spec->type !== 'heatmap',
            'better' => $metrics === [] ? 'none' : $metrics[0]->better,
        ];
    }

    /**
     * The other ways to count the same number: median and p90, never one that means nothing here.
     *
     * @return list<array{key: string, how: string}>
     */
    private function ways(PanelSpec $spec, Metric $chosen): array
    {
        $ways = array_filter($this->registry->working(), function (Metric $metric) use ($spec, $chosen): bool {
            return $metric->base === $chosen->base && $this->sound($spec, array_values(array_unique([$metric->key, ...array_slice($spec->metrics, 1)])));
        });
        if (count($ways) < 2) {
            return []; // one way is no choice, and most of those have no word for it here
        }

        return array_values(array_map(static function (Metric $metric): array {
            $words = [__('reports_builder.how.'.$metric->aggregation), $metric->clock === null ? '' : __('reports_builder.clock.'.$metric->clock)];

            return ['key' => $metric->key, 'how' => implode(' · ', array_filter($words, static fn (mixed $word): bool => is_string($word) && $word !== ''))];
        }, $ways));
    }

    private function canLead(PanelSpec $spec, Metric $metric, ReportViewer $viewer): bool
    {
        $keys = [$metric->key, ...$metric->companions];
        if ($this->sound($spec, $keys, [], [])) {
            return true;
        }
        foreach ($this->starts($spec->type, $metric, $viewer) as $dimension) {
            if ($this->sound($spec, $keys, [$dimension], [])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The order in which a breakdown is tried.
     *
     * @return list<string>
     */
    private function starts(string $type, Metric $metric, ReportViewer $viewer): array
    {
        $order = $type === 'leaderboard' ? ['agent', 'team', 'queue', 'department'] : array_filter([$metric->splits, 'queue', 'department', ...$metric->dimensions]);

        return array_values(array_filter(array_unique($order), static fn (string $dimension): bool => $dimension !== 'agent' || $viewer->seesPeople));
    }

    private function mayUse(Metric $metric, ReportViewer $viewer): bool
    {
        return ! $metric->deprecated() && ($viewer->seesPeople || $metric->privacy !== 'per_agent') && ($viewer->seesAll() || ! in_array('company_wide', $metric->notes, true));
    }

    /** @param list<string> $keys */
    private function follow(array $keys, string $dimension): bool
    {
        foreach ($this->known($keys) as $metric) {
            if (! $metric->allows($dimension)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<Metric>  $metrics
     * @return list<string>
     */
    private function withCompanions(array $metrics): array
    {
        $keys = [];
        foreach ($metrics as $metric) {
            $keys = [...$keys, $metric->key, ...$metric->companions];
        }

        return array_values(array_unique($keys));
    }

    /**
     * @param  list<string>  $keys
     * @return list<Metric>
     */
    private function known(array $keys): array
    {
        return array_values(array_filter(array_map($this->registry->find(...), $keys)));
    }

    /**
     * @param  list<string>|null  $metrics
     * @param  list<string>|null  $by
     * @param  array<string, list<string>>|null  $filters
     */
    private function sound(PanelSpec $spec, ?array $metrics = null, ?array $by = null, ?array $filters = null): bool
    {
        return $this->with($spec, $metrics ?? $spec->metrics, $by ?? $spec->by, $filters ?? $spec->filters->chosen)->faults($this->registry) === [];
    }

    /**
     * @param  list<string>  $metrics
     * @param  list<string>  $by
     * @param  array<string, list<string>>  $filters
     */
    private function with(PanelSpec $spec, array $metrics, array $by, array $filters): PanelSpec
    {
        return PanelSpec::read(['metrics' => array_values(array_unique($metrics)), 'by' => $by, 'filters' => ReportFilters::from($filters)->toArray()] + $spec->toArray());
    }
}
