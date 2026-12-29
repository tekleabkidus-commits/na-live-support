<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Operations\PlatformHealth;
use Illuminate\Http\Response;

/** `/health/platform`: "ok", or "bad" with 503. For a machine, public, and never more than that word. */
final class PlatformHealthController
{
    public function __invoke(PlatformHealth $health): Response
    {
        $ok = $health->ok();

        return new Response($ok ? 'ok' : 'bad', $ok ? 200 : 503, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }
}
