<?php

declare(strict_types=1);

namespace App\Domain\Reports\Query;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * FR-07's dates: days of the company's time zone, both ends included, and the grain that follows from the length —
 * hours up to 3 days, days up to 90, weeks up to a year, months beyond. `end` is the first instant after the range.
 */
final readonly class ReportRange
{
    public const PRESETS = ['today', 'yesterday', 'last_7_days', 'last_30_days', 'last_90_days', 'this_week', 'last_week', 'this_month', 'last_month', 'last_12_months', 'custom'];

    public const COMPARE = ['none', 'previous', 'year'];

    /** Thirteen months of history can be asked for (NFR-01); a little more for whole months. */
    private const MAX_DAYS = 800;

    private function __construct(
        public string $preset,
        public DateTimeImmutable $start,
        public DateTimeImmutable $end,
        public DateTimeZone $zone,
    ) {}

    public static function preset(string $preset, string $timezone, DateTimeImmutable $now, ?string $from = null, ?string $to = null): self
    {
        $zone = new DateTimeZone($timezone);
        $today = $now->setTimezone($zone)->setTime(0, 0);
        $day = static fn (string $change): DateTimeImmutable => $today->modify($change);

        [$start, $last] = match ($preset) {
            'today' => [$today, $today],
            'yesterday' => [$day('-1 day'), $day('-1 day')],
            'last_7_days' => [$day('-6 days'), $today],
            'last_30_days' => [$day('-29 days'), $today],
            'last_90_days' => [$day('-89 days'), $today],
            'this_week' => [$day('monday this week'), $today],
            'last_week' => [$day('monday last week'), $day('sunday last week')],
            'this_month' => [$day('first day of this month'), $today],
            'last_month' => [$day('first day of last month'), $day('last day of last month')],
            'last_12_months' => [$day('first day of this month')->modify('-12 months'), $today],
            'custom' => [self::date($from, $zone), self::date($to, $zone)],
            default => throw new InvalidArgumentException(sprintf('no range is called "%s"', $preset)),
        };
        $start = $start->setTime(0, 0);
        $last = $last->setTime(0, 0);
        if ($last < $start) {
            throw new InvalidArgumentException('the range ends before it begins');
        }
        $range = new self($preset, $start, $last->modify('+1 day'), $zone);
        if ($range->calendarDays() > self::MAX_DAYS) {
            throw new InvalidArgumentException('the range is longer than the history');
        }

        return $range;
    }

    private static function date(?string $value, DateTimeZone $zone): DateTimeImmutable
    {
        $date = is_string($value) ? DateTimeImmutable::createFromFormat('!Y-m-d', $value, $zone) : false;
        if ($date === false || $date->format('Y-m-d') !== $value || (int) $date->format('Y') < 2000) { // the year 0000 is a date to PHP and none to the database
            throw new InvalidArgumentException('a date is written as 2026-12-31');
        }

        return $date;
    }

    /** @return 'hour'|'day'|'week'|'month' */
    public function grain(): string
    {
        $days = $this->calendarDays();

        return match (true) {
            $days <= 3 => 'hour',
            $days <= 90 => 'day',
            $days <= 366 => 'week',
            default => 'month',
        };
    }

    /** Days on the calendar: a range over a clock change still has the number of days a person counts (EC-01). */
    public function calendarDays(): int
    {
        $utc = new DateTimeZone('UTC');

        $last = $this->end->modify('-1 second');

        return 1 + (int) (new DateTimeImmutable($this->start->format('Y-m-d'), $utc))->diff(new DateTimeImmutable($last->format('Y-m-d'), $utc))->days;
    }

    /**
     * The period to compare with: as many days just before, or the same dates a year earlier. A range that is still
     * running is compared with the same part of the earlier one — half a day against half a day.
     */
    public function compared(string $how, DateTimeImmutable $now): ?self
    {
        $days = $this->calendarDays();
        $earlier = match ($how) {
            'previous' => new self('custom', $this->start->modify("-{$days} days"), $this->start, $this->zone),
            'year' => new self('custom', $this->start->modify('-1 year'), $this->end->modify('-1 year'), $this->zone),
            default => null,
        };
        if ($earlier === null || $now >= $this->end || $now <= $this->start) {
            return $earlier;
        }
        $passed = intdiv($now->getTimestamp() - $this->start->getTimestamp() + 3599, 3600) * 3600;
        $cut = $earlier->start->modify("+{$passed} seconds");

        return $cut < $earlier->end ? new self('custom', $earlier->start, $cut, $this->zone) : $earlier;
    }

    public function firstDay(): string
    {
        return $this->start->format('Y-m-d');
    }

    public function lastDay(): string
    {
        return $this->end->modify('-1 second')->format('Y-m-d');
    }

    /**
     * The beginnings of every bucket, as instants. Hours are real hours: a day on which the clock goes back has 25
     * (EC-01); days, weeks and months follow the calendar.
     *
     * @return list<DateTimeImmutable>
     */
    public function buckets(string $grain): array
    {
        $out = [];
        if ($grain === 'hour') {
            for ($t = $this->start->getTimestamp(); $t < $this->end->getTimestamp(); $t += 3600) {
                $out[] = (new DateTimeImmutable('@'.$t))->setTimezone($this->zone);
            }

            return $out;
        }
        $at = match ($grain) {
            'week' => $this->start->modify('monday this week')->setTime(0, 0),
            'month' => $this->start->modify('first day of this month')->setTime(0, 0),
            default => $this->start,
        };
        while ($at < $this->end) {
            $out[] = $at;
            $at = $at->modify(match ($grain) {
                'week' => '+7 days', 'month' => '+1 month', default => '+1 day'
            });
        }

        return $out;
    }

    /** @return array{preset: string, from: string, to: string} */
    public function toArray(): array
    {
        return ['preset' => $this->preset, 'from' => $this->firstDay(), 'to' => $this->lastDay()];
    }
}
