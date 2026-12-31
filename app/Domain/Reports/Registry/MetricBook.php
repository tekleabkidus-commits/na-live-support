<?php

declare(strict_types=1);

namespace App\Domain\Reports\Registry;

use Closure;

/** The pen of the family files: short words for the shapes a number can have. */
final class MetricBook
{
    /** @var array<string, Closure(): Metric> */
    private array $entries = [];

    /** @return array<string, Closure(): Metric> */
    public function entries(): array
    {
        return $this->entries;
    }

    /** @param Closure(): Metric $make */
    public function entry(string $key, Closure $make): void
    {
        if (isset($this->entries[$key])) {
            throw new \LogicException(sprintf('the key "%s" is written twice', $key));
        }
        $this->entries[$key] = $make;
    }

    /**
     * How many.
     *
     * @param  list<string>  $by
     * @param  array<string, string|int|bool|list<string>>  $where
     * @param  list<string>  $notes
     */
    public function count(string $key, string $family, string $fact, array $by, array $where = [], string $better = 'none', ?string $splits = null, array $notes = [], string $op = 'count', string $unit = 'count', string $privacy = 'aggregate', bool $spend = false, string $kind = 'value'): void
    {
        /** @var 'count'|'seconds'|'percent'|'score'|'money'|'ratio'|'tokens'|'times' $unit */
        /** @var 'aggregate'|'per_agent' $privacy */
        /** @var 'up'|'down'|'none' $better */
        $this->entry($key, static fn (): Metric => new Metric($key, $key, $family, $kind, $unit, new Measure($fact, $op, $where), dimensions: $by, aggregation: $op, privacy: $privacy, better: $better, splits: $splits, notes: $notes, fixtures: ['tests/Contract/Reports/MetricFixturesTest.php'], daily: app(FactCatalog::class)->daily($fact), spend: $spend));
    }

    /**
     * How much of a whole, in per cent. Both sides can be opened on their own (BR-06).
     *
     * @param  list<string>  $by
     * @param  list<string>  $companions
     * @param  list<string>  $notes
     */
    public function rate(string $key, string $family, Measure $of, Measure $per, array $by, string $better = 'up', array $companions = [], array $notes = [], string $privacy = 'aggregate', string $kind = 'rate', string $unit = 'percent', bool $spend = false): void
    {
        /** @var 'count'|'seconds'|'percent'|'score'|'money'|'ratio'|'tokens'|'times' $unit */
        /** @var 'aggregate'|'per_agent' $privacy */
        /** @var 'up'|'down'|'none' $better */
        $this->entry($key, static fn (): Metric => new Metric($key, $key, $family, $kind, $unit, $of, $per, dimensions: $by, aggregation: 'rate', privacy: $privacy, better: $better, companions: $companions, notes: $notes, fixtures: ['tests/Contract/Reports/MetricFixturesTest.php'], daily: app(FactCatalog::class)->daily($of->fact), spend: $spend));
    }

    /**
     * A length of time: {base}.median, {base}.p90 and {base}.avg, and the same three in business hours as {base}_bh.…
     * — different keys, so that nobody can swap one clock for the other unseen (FR-01).
     *
     * @param  list<string>  $by
     * @param  list<string>  $notes
     * @param  list<string>  $ops
     * @param  'up'|'down'|'none'  $better
     * @param  array<string, string|int|bool|list<string>>  $where
     */
    public function duration(string $base, string $family, string $fact, array $by, bool $businessHours = false, array $notes = [], array $ops = ['median', 'p90', 'avg'], string $better = 'down', array $where = []): void
    {
        foreach ($businessHours ? [['', 'calendar', '_bh'], ['_bh', 'business', '']] : [['', null, null]] as [$suffix, $clock, $other]) {
            foreach ($ops as $op) {
                $key = $base.$suffix.'.'.$op;
                $this->entry($key, static fn (): Metric => new Metric($key, $base, $family, 'value', 'seconds', new Measure($fact.$suffix, $op, $where), dimensions: $by, aggregation: $op, better: $better, clock: $clock, otherClock: $other === null ? null : $base.$other.'.'.$op, notes: $notes, fixtures: ['tests/Contract/Reports/MetricFixturesTest.php']));
            }
        }
    }

    /**
     * What is true now, read from the live tier and from nowhere else (BR-03).
     *
     * @param  list<string>  $by
     */
    public function live(string $key, string $family, string $unit, array $by = [], string $privacy = 'aggregate'): void
    {
        /** @var 'count'|'seconds'|'percent'|'score'|'money'|'ratio'|'tokens'|'times' $unit */
        /** @var 'aggregate'|'per_agent' $privacy */
        $this->entry($key, static fn (): Metric => new Metric($key, $key, $family, 'live', $unit, new Measure('live'), dimensions: $by, aggregation: 'now', privacy: $privacy, tier: 'realtime', fixtures: ['tests/Feature/Reports/LiveFloorTest.php']));
    }
}
