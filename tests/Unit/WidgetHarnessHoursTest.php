<?php

declare(strict_types=1);

use App\Console\Commands\Widget\WidgetHarness;
use App\Domain\Sla\Clock\CalendarSnapshot;
use App\Domain\Sla\Clock\IntervalSet;

/*
| Doc 13 F11 / F09 — the browser tests close the calendar and then expect it to be closed. That must
| hold at every minute of the day, midnight included, and for as long as a browser run can take.
*/
it('is closed at every minute of the day, and for five hours after', function (): void {
    $midnight = new DateTimeImmutable('2026-01-05T00:00:30', new DateTimeZone('Africa/Addis_Ababa'));

    $open = [];
    for ($minute = 0; $minute < 1440; $minute++) {
        $now = $midnight->modify("+{$minute} minutes");
        $calendar = CalendarSnapshot::fromArray([
            'timezone' => 'Africa/Addis_Ababa',
            'weekdays' => array_fill(1, 7, [WidgetHarness::closedShift($now)]),
            'holidays' => [],
        ]);
        if (! $calendar->windowsBetween(IntervalSet::us($now), IntervalSet::us($now->modify('+5 hours')))->isEmpty()) {
            $open[] = $now->format('H:i');
        }
        // …and it does open again, so that the widget has a time to show.
        expect($calendar->windowsBetween(IntervalSet::us($now), IntervalSet::us($now->modify('+1 day')))->isEmpty())->toBeFalse();
    }

    expect($open)->toBe([]);
});
