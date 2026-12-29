<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gives every staff page the words of its account links — "Security", "Sign
 * out" — and of the bar an ended session shows (Doc 02 FR-13, Doc 07 SEC-03).
 * Every shell draws them, so they ride Inertia's shared props instead of each
 * controller. Shared on each request, never at boot (Octane flushes shared
 * props between requests). A visitor who is not signed in gets nothing.
 */
final class ShareAccountNav
{
    public function handle(Request $request, Closure $next): Response
    {
        Inertia::share('account_nav', static function () use ($request): ?array {
            if ($request->user('staff') === null) {
                return null;
            }

            return [
                'security_href' => '/security',
                'sign_in_href' => '/login',
                'label' => (string) __('auth.account.label'),
                'security' => (string) __('auth.account.security'),
                'sign_out' => (string) __('auth.account.sign_out'),
                'sign_out_failed' => (string) __('auth.account.sign_out_failed'),
                'unsent_warning' => (string) __('auth.account.unsent_warning'),
                'stay_signed_in' => (string) __('auth.account.stay_signed_in'),
                'sign_out_anyway' => (string) __('auth.account.sign_out_anyway'),
                'signed_out' => (string) __('auth.account.signed_out'),
                'sign_in_again' => (string) __('auth.account.sign_in_again'),
                'signed_out_hint' => (string) __('auth.account.signed_out_hint'),
            ];
        });

        /** @var Response $response */
        $response = $next($request);

        return $response;
    }
}
