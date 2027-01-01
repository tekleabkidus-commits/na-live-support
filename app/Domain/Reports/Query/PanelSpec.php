<?php

declare(strict_types=1);

namespace App\Domain\Reports\Query;

use App\Domain\Reports\Registry\Dimensions;
use App\Domain\Reports\Registry\Metric;
use App\Domain\Reports\Registry\MetricRegistry;
use App\Domain\Reports\Registry\MetricUnknown;
use App\Domain\Reports\Support\Cast;
use Throwable;

/**
 * One panel, whoever drew it: a part of a report page and a widget of somebody's dashboard have the same shape (FR-13),
 * and only a shape the registry allows can be made. What is wrong is said in words a person can act on.
 */
final readonly class PanelSpec
{
    /** type → the tier it belongs to, how many numbers it takes and how many dimensions */
    public const TYPES = [
        'kpi_card' => ['tier' => 'any', 'metrics' => 4, 'by' => [0, 0]],
        'line' => ['tier' => 'historical', 'metrics' => 4, 'by' => [0, 1]],
        'bar' => ['tier' => 'historical', 'metrics' => 2, 'by' => [1, 2]],
        'pie' => ['tier' => 'historical', 'metrics' => 1, 'by' => [1, 1]],
        'table' => ['tier' => 'historical', 'metrics' => 10, 'by' => [1, 2]],
        'heatmap' => ['tier' => 'historical', 'metrics' => 1, 'by' => [0, 0]],
        'leaderboard' => ['tier' => 'historical', 'metrics' => 5, 'by' => [1, 1]],
        'activity_feed' => ['tier' => 'realtime', 'metrics' => 0, 'by' => [0, 0]],
    ];

    /** The fault of a number whose own class fails: an error of ours, never a reason to change the panel (FS-05). */
    public const BROKEN = 'metric_broken';

    /** More bands than this nobody can tell apart on one bar. */
    private const BANDS = 10;

    /** Other ways to draw the same data: a strip of states per day, steps from low to high. */
    public const DRAW = ['strip', 'steps'];

    /**
     * @param  list<string>  $metrics
     * @param  list<string>  $by
     * @param  array{targets?: list<array{upto: float|null, tone: string, text: string}>, limit?: int, stacked?: bool, sort?: string, draw?: string}  $options
     */
    private function __construct(
        public string $type,
        public array $metrics,
        public array $by,
        public ReportFilters $filters,
        public string $compare,
        public array $options,
        public ?string $title,
    ) {}

    /**
     * Without a judgement about the registry: a stored widget may have grown old (T-07).
     *
     * @param  array<string, mixed>  $input
     */
    public static function read(array $input): self
    {
        $type = Cast::str($input['type'] ?? null) ?? '';
        $compare = Cast::str($input['compare'] ?? null) ?? 'none';
        $options = Cast::map($input['options'] ?? null);
        $targets = [];
        foreach (array_slice(is_array($options['targets'] ?? null) ? $options['targets'] : [], 0, self::BANDS) as $band) {
            $band = Cast::map($band);
            $targets[] = ['upto' => isset($band['upto']) ? Cast::number($band['upto']) : null, 'tone' => Cast::str($band['tone'] ?? null) ?? 'neutral', 'text' => mb_substr(Cast::str($band['text'] ?? null) ?? '', 0, 80)];
        }

        return new self(
            $type,
            array_values(array_unique(Cast::strings($input['metrics'] ?? []))),
            array_values(array_unique(Cast::strings($input['by'] ?? []))),
            ReportFilters::from($input['filters'] ?? []),
            in_array($compare, ReportRange::COMPARE, true) ? $compare : 'none',
            array_filter([
                'targets' => $targets, 'limit' => isset($options['limit']) ? max(1, min(100, Cast::int($options['limit']))) : null,
                'stacked' => ($options['stacked'] ?? null) === true ? true : null, 'sort' => Cast::str($options['sort'] ?? null),
                'draw' => in_array($options['draw'] ?? null, self::DRAW, true) ? $options['draw'] : null,
            ], static fn (mixed $value): bool => $value !== null && $value !== []),
            isset($input['title']) ? mb_substr(Cast::str($input['title']) ?? '', 0, 120) : null,
        );
    }

    /**
     * Why this panel cannot be built: a list of {code, metric?, dimension?, needs?}. Empty = it is sound.
     *
     * @return list<array{code: string, metric?: string, dimension?: string, needs?: list<string>}>
     */
    public function faults(MetricRegistry $registry): array
    {
        $rule = self::TYPES[$this->type] ?? null;
        if ($rule === null) {
            return [['code' => 'type_unknown']];
        }
        $faults = [];
        if ($this->type === 'activity_feed') {
            return $this->metrics === [] ? [] : [['code' => 'feed_takes_no_metric']];
        }
        if ($this->metrics === []) {
            $faults[] = ['code' => 'metric_missing'];
        }
        if (count($this->metrics) > $rule['metrics']) {
            $faults[] = ['code' => 'too_many_metrics'];
        }
        if (count($this->by) < $rule['by'][0]) {
            $faults[] = ['code' => 'dimension_missing'];
        }
        if (count($this->by) > $rule['by'][1]) {
            $faults[] = ['code' => 'too_many_dimensions'];
        }
        $tiers = [];
        $units = [];
        foreach ($this->metrics as $key) {
            try {
                $metric = $registry->get($key);
            } catch (MetricUnknown) {
                $faults[] = ['code' => 'metric_unknown', 'metric' => $key];

                continue;
            } catch (Throwable) {
                $registry->find($key); // says so in the log
                $faults[] = ['code' => self::BROKEN, 'metric' => $key];

                continue;
            }
            $tiers[$metric->tier] = true;
            $units[$metric->unit] = true;
            if ($metric->deprecated()) {
                $faults[] = ['code' => 'metric_deprecated', 'metric' => $key, 'needs' => [(string) $metric->replacedBy]];
            }
            if ($rule['tier'] === 'historical' && $metric->live()) {
                $faults[] = ['code' => 'live_in_history', 'metric' => $key]; // BR-03
            }
            foreach ([...$this->by, ...array_keys($this->filters->chosen)] as $dimension) {
                if (! $metric->allows($dimension)) {
                    $faults[] = ['code' => 'dimension_not_allowed', 'metric' => $key, 'dimension' => $dimension];
                }
            }
            if ($this->type === 'heatmap' && ($metric->daily || $metric->of->op === 'running')) {
                $faults[] = ['code' => 'no_hours', 'metric' => $key];
            }
            $lacking = array_values(array_diff($metric->companions, $this->metrics));
            if ($lacking !== []) {
                $faults[] = ['code' => 'companions_missing', 'metric' => $key, 'needs' => $lacking]; // BR-05
            }
        }
        if (count($tiers) > 1) {
            $faults[] = ['code' => 'tiers_mixed'];
        }
        if (in_array($this->type, ['line', 'bar'], true) && count($units) > 1 && ! $this->isTriad($registry)) {
            $faults[] = ['code' => 'units_mixed']; // two axes on one chart mislead
        }
        if ($this->type === 'leaderboard' && $this->by !== ['agent'] && $this->by !== ['team'] && $this->by !== ['queue'] && $this->by !== ['department']) {
            $faults[] = ['code' => 'leaderboard_of_whom'];
        }
        foreach ($this->options['targets'] ?? [] as $band) {
            if (! in_array($band['tone'], ['good', 'warning', 'bad', 'neutral'], true)) {
                $faults[] = ['code' => 'band_tone'];
            }
        }

        return $faults;
    }

    /** The triad is drawn as three charts beside each other, each with an axis of its own. */
    public function isTriad(MetricRegistry $registry): bool
    {
        foreach ($this->metrics as $key) {
            if (($registry->find($key)->companions ?? []) !== []) {
                return true;
            }
        }

        return false;
    }

    public function live(MetricRegistry $registry): bool
    {
        return $this->type === 'activity_feed' || ($this->metrics !== [] && $registry->find($this->metrics[0])?->live() === true);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return array_filter([
            'type' => $this->type, 'metrics' => $this->metrics, 'by' => $this->by, 'filters' => $this->filters->toArray(), 'compare' => $this->compare, 'options' => $this->options, 'title' => $this->title,
        ], static fn (mixed $value): bool => $value !== null && $value !== []) + ['metrics' => $this->metrics];
    }

    /** @return list<Metric> those of its numbers that the registry still knows */
    public function known(MetricRegistry $registry): array
    {
        return array_values(array_filter(array_map($registry->find(...), $this->metrics)));
    }

    /** A dimension whose values have a name of their own, so a deleted one can be told apart (EC-11). */
    public static function named(string $dimension): bool
    {
        return in_array($dimension, Dimensions::NAMED, true) || (Dimensions::FAMILY[$dimension] ?? false);
    }
}
