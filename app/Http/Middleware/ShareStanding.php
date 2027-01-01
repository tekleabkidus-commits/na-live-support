<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Foundation\Tenancy\TenantState;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * The full-width banner above a page (Doc 01 §8): how the company stands right now, when that
 * is something everybody on the page must know.
 *
 * FR-05: a suspended company has no staff page, so the one surface that is left is the
 * sign-in card, in the browser of somebody who was just signed out (EnforceTenantState put the
 * state into that fresh session). A stranger's sign-in page says nothing (Doc 02 SEC-01).
 */
final class ShareStanding
{
    public function handle(Request $request, Closure $next): Response
    {
        Inertia::share('standing', static function () use ($request): array {
            $state = $request->hasSession() && $request->user('staff') === null ? $request->session()->get(EnforceTenantState::CLOSED_STATE) : null;
            $closed = is_string($state) ? TenantState::tryFrom($state) : null;

            return ['closed' => $closed === null ? null : (string) __($closed->bannerI18nKey())];
        });

        /** @var Response $response */
        $response = $next($request);

        return $response;
    }
}
