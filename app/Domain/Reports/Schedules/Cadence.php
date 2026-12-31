<?php

declare(strict_types=1);

namespace App\Domain\Reports\Schedules;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * When a schedule is due: a time on the wall clock of the company, every day, on one weekday, or on one day of the month.
 *
 * It walks over calendar days, never over 24 hours, so a clock change moves nothing. A time that is left out on the day
 * the clock goes forward comes as much later as the clock jumps (02:30 is 03:30); one that comes twice is the first of the two. The 31st is the
 * last day of a shorter month.
 */
final readonly class Cadence
{
    public const KINDS = ['daily', 'weekly', 'monthly'];

    public function __construct(public string $kind, public string $time, public ?int $day = null)
    {
        $most = match ($kind) {
            'daily' => 0, 'weekly' => 7, 'monthly' => 31, default => throw new InvalidArgumentException('cadence')
        };
        if (preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $time) !== 1) {
            throw new InvalidArgumentException('time');
        }
        if ($most === 0 ? $day !== null : ($day === null || $day < 1 || $day > $most)) {
            throw new InvalidArgumentException('day');
        }
    }

    /** The first due time after this instant. */
    public function after(DateTimeImmutable $instant, DateTimeZone $zone): DateTimeImmutable
    {
        $day = $instant->setTimezone($zone)->setTime(0, 0);
        for ($i = 0; $i < 64; $i++) {
            $date = $day->modify("+{$i} days");
            if ($this->falls($date)) {
                $due = $this->on($date, $zone);
                if ($due > $instant) {
                    return $due;
                }
            }
        }
        throw new InvalidArgumentException('no due time'); // cannot be reached: 64 days hold every weekday and two ends of a month
    }

    /**
     * Every due time from $first up to and with $until, oldest first; the newest ones where there are more than can be told.
     *
     * @return list<DateTimeImmutable>
     */
    public function between(DateTimeImmutable $first, DateTimeImmutable $until, DateTimeZone $zone, int $most = 100): array
    {
        $out = [];
        for ($at = $first; $at <= $until; $at = $this->after($at, $zone)) {
            $out[] = $at;
            if (count($out) > $most) {
                array_shift($out);
            }
        }

        return $out;
    }

    private function falls(DateTimeImmutable $date): bool
    {
        return match ($this->kind) {
            'daily' => true,
            'weekly' => (int) $date->format('N') === $this->day,
            default => (int) $date->format('j') === min((int) $this->day, (int) $date->format('t')),
        };
    }

    private function on(DateTimeImmutable $date, DateTimeZone $zone): DateTimeImmutable
    {
        $due = new DateTimeImmutable($date->format('Y-m-d').' '.$this->time.':00', $zone);
        $earlier = (new DateTimeImmutable('@'.($due->getTimestamp() - 3600)))->setTimezone($zone);

        return $earlier->format('Y-m-d H:i') === $due->format('Y-m-d H:i') ? $earlier : $due;
    }
}
