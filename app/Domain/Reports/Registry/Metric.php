<?php

declare(strict_types=1);

namespace App\Domain\Reports\Registry;

/**
 * Doc 15 FR-01 — one entry of the dictionary. Everything a surface may know about a number is here: what it is called,
 * what it means, how it is made, how it may be cut, and who may see it. No surface has a formula of its own (BR-01).
 */
final readonly class Metric
{
    /** kinds: value = one measure · rate = of/per × 100 · share = of/(of+per) × 100 · rest = 100 − of/per × 100 · ratio = of/per · per_day = value ÷ days · pace = value ÷ hours that passed · per_hour = of ÷ hours of work · load = open work ÷ capacity · balance = most ÷ least · live = now-state */
    public const KINDS = ['value', 'rate', 'share', 'rest', 'ratio', 'per_day', 'pace', 'per_hour', 'load', 'balance', 'live'];

    /** Two sides, but one list (BR-06): room is a setting, and the fullest and the emptiest desk are both in the same work. */
    public const ONE_LIST = ['load', 'balance'];

    /**
     * @param  string  $key  never renamed, never used again for something else (FR-03)
     * @param  string  $base  the group of keys that differ in their aggregation only; carries the label and the formula sentence
     * @param  'count'|'seconds'|'percent'|'score'|'money'|'ratio'|'tokens'|'times'  $unit
     * @param  list<string>  $dimensions  how it may be cut and filtered
     * @param  'aggregate'|'per_agent'  $privacy
     * @param  'historical'|'realtime'  $tier
     * @param  'up'|'down'|'none'  $better  which direction is good news, for the colour of a delta
     * @param  ?string  $splits  the dimension a distribution is drawn by
     * @param  list<string>  $companions  numbers that must stand beside it (BR-05)
     * @param  list<string>  $notes  extra sentences of the disclosure: merged, event_team, company_wide …
     * @param  list<string>  $fixtures  the golden corpora that prove it (FR-03)
     */
    public function __construct(
        public string $key,
        public string $base,
        public string $family,
        public string $kind,
        public string $unit,
        public Measure $of,
        public ?Measure $per = null,
        public array $dimensions = [],
        public string $aggregation = 'count',
        public string $privacy = 'aggregate',
        public string $tier = 'historical',
        public string $better = 'none',
        public ?string $clock = null,
        public ?string $otherClock = null,
        public ?string $splits = null,
        public array $companions = [],
        public array $notes = [],
        public array $fixtures = [],
        public int $version = 1,
        public ?string $replacedBy = null,
        public bool $daily = false,
        public bool $spend = false,
    ) {}

    public function deprecated(): bool
    {
        return $this->replacedBy !== null;
    }

    public function allows(string $dimension): bool
    {
        return in_array($dimension, $this->dimensions, true);
    }

    public function live(): bool
    {
        return $this->tier === 'realtime';
    }

    /** @return list<string> every fact it is made of */
    public function facts(): array
    {
        return array_values(array_unique($this->per === null ? [$this->of->fact] : [$this->of->fact, $this->per->fact]));
    }

    /** The last part of the translation keys reports.metric.{…}. */
    public function slug(): string
    {
        return str_replace('.', '_', $this->base);
    }
}
