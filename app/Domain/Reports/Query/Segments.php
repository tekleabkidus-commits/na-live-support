<?php

declare(strict_types=1);

namespace App\Domain\Reports\Query;

use DateTimeImmutable;

/**
 * Which stored rows cover a stretch of time without a gap or an overlap: whole closed months from the month rows, whole
 * days from the day rows, the rest from the hours (NFR-01). Month rows answer only a total or a
 * series by the month: a series by the day read from them would put the whole month on its first day.
 */
final class Segments
{
    /**
     * @param  string  $grain  'total', or the step of the series: hour, day, week, month
     * @return list<array{grain: 'hour'|'day'|'month', from: string, until: string}>
     */
    public static function cover(DateTimeImmutable $start, DateTimeImmutable $end, string $grain, ?DateTimeImmutable $monthsUntil): array
    {
        if ($start >= $end) {
            return [];
        }
        if ($grain === 'hour') {
            return [self::piece('hour', $start, $end)];
        }
        $firstDay = $start->format('H:i:s') === '00:00:00' ? $start : $start->modify('+1 day')->setTime(0, 0);
        $lastDay = $end->setTime(0, 0);
        if ($firstDay >= $lastDay) {
            return [self::piece('hour', $start, $end)];
        }
        $out = [];
        if ($start < $firstDay) {
            $out[] = self::piece('hour', $start, $firstDay);
        }
        $firstMonth = $firstDay->format('d') === '01' ? $firstDay : $firstDay->modify('first day of next month');
        $lastMonth = $lastDay->modify('first day of this month');
        if ($monthsUntil !== null && $monthsUntil < $lastMonth) {
            $lastMonth = $monthsUntil->setTimezone($start->getTimezone());
        }
        if (in_array($grain, ['total', 'month'], true) && $monthsUntil !== null && $firstMonth < $lastMonth) {
            if ($firstDay < $firstMonth) {
                $out[] = self::piece('day', $firstDay, $firstMonth);
            }
            $out[] = self::piece('month', $firstMonth, $lastMonth);
            if ($lastMonth < $lastDay) {
                $out[] = self::piece('day', $lastMonth, $lastDay);
            }
        } else {
            $out[] = self::piece('day', $firstDay, $lastDay);
        }
        if ($lastDay < $end) {
            $out[] = self::piece('hour', $lastDay, $end);
        }

        return $out;
    }

    /**
     * @param  'hour'|'day'|'month'  $grain
     * @return array{grain: 'hour'|'day'|'month', from: string, until: string}
     */
    private static function piece(string $grain, DateTimeImmutable $from, DateTimeImmutable $until): array
    {
        return ['grain' => $grain, 'from' => $from->format('Y-m-d\TH:i:sP'), 'until' => $until->format('Y-m-d\TH:i:sP')];
    }
}
