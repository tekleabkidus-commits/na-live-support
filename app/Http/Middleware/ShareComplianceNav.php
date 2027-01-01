<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Rbac\ComplianceNav;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/** Gives every staff page the menu's audit and privacy rows. On each request, for ShareTelegramNav's reason. */
final class ShareComplianceNav
{
    public function __construct(private readonly ComplianceNav $nav) {}

    public function handle(Request $request, Closure $next): Response
    {
        Inertia::share('compliance_nav', fn (): array => $this->nav->for($request));

        /** @var Response $response */
        $response = $next($request);

        return $response;
    }
}
