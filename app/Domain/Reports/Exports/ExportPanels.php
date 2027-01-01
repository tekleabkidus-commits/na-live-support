<?php

declare(strict_types=1);

namespace App\Domain\Reports\Exports;

use App\Domain\Reports\Dashboards\BoardReader;
use App\Domain\Reports\Pages\ReportBook;
use App\Domain\Reports\Query\PanelSpec;
use App\Domain\Reports\Registry\Metric;
use App\Domain\Reports\Registry\MetricRegistry;
use App\Domain\Reports\Support\Cast;
use App\Models\User;
use InvalidArgumentException;

/**
 * Which panels stand in a file, by the same definitions the page is drawn from: ReportBook for a report, the stored widgets
 * for a dashboard. A schedule can name replacements for retired numbers, which its owner chose (EC-06, B5-I10).
 */
final class ExportPanels
{
    public function __construct(
        private readonly ReportBook $book,
        private readonly BoardReader $boards,
        private readonly MetricRegistry $registry,
        private readonly ExportWords $words,
    ) {}

    /**
     * @param  array<string, string>  $swaps  retired key → the key chosen instead
     * @return array{title: string, panels: list<array{title: string, spec: ?PanelSpec, card: bool}>} spec null = its filters can no longer be read
     *
     * @throws ExportRefused when the dashboard is gone or not this person's to see
     */
    public function of(ExportTarget $target, User $user, array $swaps = []): array
    {
        if ($target->kind === 'report') {
            $panels = [];
            foreach ($this->book->kpis($target->key) as $name => $spec) {
                $panels[] = ['title' => $this->words->panel($spec, $target->key, $name), 'spec' => $this->swapped($spec, $swaps), 'card' => true];
            }
            foreach ($this->book->panels($target->key) as $name => $panel) {
                $panels[] = ['title' => $this->words->panel($panel['spec'], $target->key, $name), 'spec' => $this->swapped($panel['spec'], $swaps), 'card' => false];
            }

            return ['title' => $this->words->family($target->key), 'panels' => $panels];
        }
        $board = $target->kind === 'dashboard' ? $this->boards->find($target->key, $user) : null;
        if ($board === null) {
            throw new ExportRefused(ExportRefused::TARGET);
        }
        $widgets = $board->widgets;
        usort($widgets, static fn ($a, $b): int => [$a->y, $a->x] <=> [$b->y, $b->x]); // read as the eye reads the grid
        $panels = [];
        foreach ($widgets as $widget) {
            try {
                $spec = $this->swapped($widget->panel(), $swaps);
                $panels[] = ['title' => $this->words->panel($spec), 'spec' => $spec, 'card' => false];
            } catch (InvalidArgumentException) {
                $panels[] = ['title' => Cast::str($widget->spec['title'] ?? null) ?? $this->words->say('file.panel'), 'spec' => null, 'card' => false];
            }
        }

        return ['title' => $board->name, 'panels' => $panels];
    }

    /** Whether people's own figures stand in it, so that losing the right to them matters (EC-10, BR-04). */
    public function namesPeople(ExportTarget $target, User $user): bool
    {
        if ($target->kind === 'list') {
            return true; // the list has an agent column
        }
        foreach ($this->of($target, $user)['panels'] as $panel) {
            if ($panel['spec'] !== null && $this->personal($panel['spec'])) {
                return true;
            }
        }

        return false;
    }

    public function personal(PanelSpec $spec): bool
    {
        return in_array('agent', $spec->by, true) || isset($spec->filters->chosen['agent'])
            || array_filter($spec->known($this->registry), static fn (Metric $metric): bool => $metric->privacy === 'per_agent') !== [];
    }

    /**
     * What stops a standing order: a retired number, or a panel that cannot be drawn any more (EC-06, T-07).
     *
     * @param  array<string, string>  $swaps
     * @return list<array{panel: string, code: string, metric: ?string, instead: ?string}>
     */
    public function faults(ExportTarget $target, User $user, array $swaps = []): array
    {
        $out = [];
        foreach ($this->of($target, $user, $swaps)['panels'] as $panel) {
            foreach ($panel['spec']?->faults($this->registry) ?? [['code' => 'filter_unknown']] as $fault) {
                if ($fault['code'] === PanelSpec::BROKEN) {
                    continue; // our fault for a while, not an order that has grown old: the file names the panel it lacks (FS-05)
                }
                $out[] = ['panel' => $panel['title'], 'code' => $fault['code'], 'metric' => $fault['metric'] ?? null, 'instead' => $fault['code'] === 'metric_deprecated' ? ($fault['needs'][0] ?? null) : null];
            }
        }

        return $out;
    }

    /** @param array<string, string> $swaps */
    private function swapped(PanelSpec $spec, array $swaps): PanelSpec
    {
        if ($swaps === [] || array_intersect($spec->metrics, array_keys($swaps)) === []) {
            return $spec;
        }

        return PanelSpec::read(['metrics' => array_map(static fn (string $key): string => $swaps[$key] ?? $key, $spec->metrics)] + $spec->toArray());
    }
}
