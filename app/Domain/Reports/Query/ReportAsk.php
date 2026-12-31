<?php

declare(strict_types=1);

namespace App\Domain\Reports\Query;

use App\Domain\Reports\Store\ReportClock;
use App\Domain\Reports\Support\Cast;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Range, comparison and filters as a person or a program sends them — the same words on every door, and kept as they are. */
final readonly class ReportAsk
{
    public function __construct(public ReportRange $range, public string $compare, public ReportFilters $filters) {}

    /**
     * @param  array<string, mixed>  $input  preset, from, to, compare, filters
     *
     * @throws InvalidArgumentException with a sentence that says what is wrong
     */
    public static function from(array $input): self
    {
        $compare = Cast::str($input['compare'] ?? null) ?? 'none';
        if (! in_array($compare, ReportRange::COMPARE, true)) {
            throw new InvalidArgumentException(sprintf('"%s" is no period to compare with', $compare));
        }
        /** @var object{now: string} $row */
        $row = DB::selectOne('SELECT clock_timestamp()::text AS now');
        $range = ReportRange::preset(
            Cast::str($input['preset'] ?? null) ?? 'last_7_days',
            app(ReportClock::class)->timezone(),
            new \DateTimeImmutable($row->now),
            Cast::str($input['from'] ?? null),
            Cast::str($input['to'] ?? null),
        );

        return new self($range, $compare, ReportFilters::from($input['filters'] ?? []));
    }

    /** @return array{preset: string, from: string, to: string, compare: string, filters: object} */
    public function toArray(): array
    {
        return $this->range->toArray() + ['compare' => $this->compare, 'filters' => (object) $this->filters->toArray()];
    }

    /**
     * What can be kept for later: a moving range by its name, a fixed one by its days.
     *
     * @return array<string, mixed>
     */
    public function toKeep(): array
    {
        return ['preset' => $this->range->preset, 'compare' => $this->compare, 'filters' => (object) $this->filters->toArray()] + ($this->range->preset === 'custom' ? ['from' => $this->range->firstDay(), 'to' => $this->range->lastDay()] : []);
    }
}
