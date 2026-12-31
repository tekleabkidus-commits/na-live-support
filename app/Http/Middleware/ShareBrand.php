<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Branding\GuestBrand;
use App\Domain\Branding\PageLook;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Doc 16 FR-01: every page knows whose it is. The browser remembers the company somebody signed in
 * to, so the sign-in page has its look the next time; the cookie is encrypted and opens nothing.
 */
final class ShareBrand
{
    public function __construct(private readonly PageLook $look) {}

    public function handle(Request $request, Closure $next): Response
    {
        Inertia::share('brand', fn (): ?array => $this->look->shared($request));

        /** @var Response $response */
        $response = $next($request);

        $user = $request->user('staff');
        if ($user instanceof User && $request->cookie(GuestBrand::COOKIE) !== $user->tenantId()) {
            $response->headers->setCookie(cookie(GuestBrand::COOKIE, $user->tenantId(), GuestBrand::DAYS * 1440, secure: true, httpOnly: true, sameSite: 'lax'));
        }

        return $response;
    }
}
