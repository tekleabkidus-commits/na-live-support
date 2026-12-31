<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Rbac\ReportNav;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gives the staff pages the links of the report area (Doc 15 §8). Shared on each request and read when the page is
 * rendered, for the reasons written in ShareTelegramNav.
 */
final class ShareReportNav
{
    public function __construct(private readonly ReportNav $nav) {}

    public function handle(Request $request, Closure $next): Response
    {
        Inertia::share('report_nav', fn (): ?array => $this->nav->for($request));

        /** @var Response $response */
        $response = $next($request);

        return $response;
    }
}
