<?php

declare(strict_types=1);

use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| Doc 12 FR-25 / SEC-05, Doc 13 T-08 — the star rating and the widget's beacons
| are limited SEPARATELY
|--------------------------------------------------------------------------
|
| Laravel counts a plain `throttle:N,1` per client address, not per route. The
| two doors shared one count, so thirty beacons (fifteen people opening the chat
| behind one address) refused the next customer's score. Each door now names its
| own count. Both limits still stand, and the last two tests hold them.
|
| The count lives in Redis for a minute, so every test uses an address of its own.
*/

function throttleScene(): string
{
    [, , $key] = widgetFixture();
    resetWidgetClient();
    test()->withServerVariables(['REMOTE_ADDR' => sprintf('10.%d.%d.%d', random_int(0, 255), random_int(0, 255), random_int(1, 254))]);

    return $key;
}

/**
 * One request from the widget. An unknown survey token answers 404: it REACHED the rating code.
 * Each score carries its own token, as each customer's does (one token has a limit of its own, ten a minute).
 */
function throttleProbe(string $key, string $door): int
{
    $body = $door === 'csat' ? ['token' => 'unknown-'.Str::random(40), 'score' => 5] : ['kind' => 'load'];

    return test()->withHeaders(['X-Tenant-Key' => $key, 'Origin' => WIDGET_ORIGIN])
        ->postJson('/api/widget/v1/'.$door, $body)->status();
}

/** @return list<int> the distinct answers */
function throttleProbes(string $key, string $door, int $times): array
{
    $seen = [];
    for ($i = 0; $i < $times; $i++) {
        $seen[] = throttleProbe($key, $door);
    }

    return array_values(array_unique($seen));
}

it('SEC-05: a full minute of beacons from one address does not refuse a star rating', function (): void {
    $key = throttleScene();

    expect(throttleProbes($key, 'beacon', 120))->toBe([204])
        ->and(throttleProbe($key, 'csat'))->toBe(404);
});

it('T-08: a full minute of star ratings from one address does not use up the beacons', function (): void {
    $key = throttleScene();

    expect(throttleProbes($key, 'csat', 30))->toBe([404])
        ->and(throttleProbes($key, 'beacon', 120))->toBe([204]);
});

it('SEC-05: the rating door is still limited — the 31st in one minute is refused', function (): void {
    $key = throttleScene();

    expect(throttleProbes($key, 'csat', 30))->toBe([404])
        ->and(throttleProbe($key, 'csat'))->toBe(429);
});

it('T-08: the beacon door is still limited — the 121st in one minute is refused', function (): void {
    $key = throttleScene();

    expect(throttleProbes($key, 'beacon', 120))->toBe([204])
        ->and(throttleProbe($key, 'beacon'))->toBe(429);
});
