<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Operations\PlatformHealth;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

/** `/health/platform`: "ok", or "bad" with 503. For a machine, public, and never more than that word. */
final class PlatformHealthController
{
    /** From one address. An outside checker asks once a minute, some from several places. */
    private const PER_MINUTE = 60;

    public function __invoke(Request $request, PlatformHealth $health): Response
    {
        if ($this->tooOften($request)) {
            return self::answer('', 429);
        }
        $ok = $health->ok();

        return self::answer($ok ? 'ok' : 'bad', $ok ? 200 : 503);
    }

    /**
     * Not the `throttle` middleware: it counts in the fast cache, and without that cache it would
     * answer with an error page. Then nothing is counted here, and the answer is "bad" anyway.
     */
    private function tooOften(Request $request): bool
    {
        $key = 'platform:health:'.sha1((string) $request->ip());

        try {
            $limiter = app(RateLimiter::class);
            if ($limiter->tooManyAttempts($key, self::PER_MINUTE)) {
                return true;
            }
            $limiter->hit($key, 60);
        } catch (Throwable) {
            // See above.
        }

        return false;
    }

    private static function answer(string $word, int $status): Response
    {
        return new Response($word, $status, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }
}
