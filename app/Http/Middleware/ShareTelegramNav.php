<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Rbac\TelegramNav;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gives every staff page the Backoffice menu's Telegram row. Shared on each
 * request, never in a provider's boot(): Octane boots once and flushes Inertia's
 * shared props between requests, so a row shared at boot is gone from the second
 * request on. The closure runs when the page is rendered, after authentication.
 */
final class ShareTelegramNav
{
    public function __construct(private readonly TelegramNav $nav) {}

    public function handle(Request $request, Closure $next): Response
    {
        Inertia::share('telegram_nav', fn (): ?array => $this->nav->for($request));

        /** @var Response $response */
        $response = $next($request);

        return $response;
    }
}
