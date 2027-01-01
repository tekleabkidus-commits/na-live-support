<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Rbac\BackofficeNav;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Doc 16 FR-12 and AC-10: every Backoffice page draws the same menu and the same ◼ button, so
 * both ride the shared props (the ShareTelegramNav pattern, and for the same reason: Octane).
 */
final class ShareBackofficeNav
{
    public function __construct(private readonly BackofficeNav $nav) {}

    public function handle(Request $request, Closure $next): Response
    {
        Inertia::share('backoffice_nav', fn (): ?array => $this->nav->for($request));
        Inertia::share('language_names', static fn (): mixed => __('ref.language_own')); // each by its own name

        /** @var Response $response */
        $response = $next($request);

        return $response;
    }
}
