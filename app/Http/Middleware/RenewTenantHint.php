<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\Auth\Sessions\TenantHint;
use Closure;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every signed-in answer renews the tenant-hint cookie (Doc 02 FR-10/FR-11).
 *
 * THE FAULT THIS REPAIRS. The hint was written once, at sign-in, with a life
 * of session.lifetime (120 minutes) — while the session cookie beside it is
 * re-issued on every answer. Two hours after sign-in the hint died, the
 * session handler looked in the guest keyspace, found nothing, and a working
 * agent's inbox went dead in the middle of a shift.
 *
 * WHAT IT DOES NOT DO. It is not a session limit and extends none: the limits
 * are auth.session.idle_minutes and auth.session.absolute_hours, enforced
 * server-side by EnforceSessionLifetime. It renews only for a principal that
 * is STILL signed in when the answer leaves — so a sign-out, an expired
 * session and a discarded (mismatched-hint) session get nothing.
 *
 * WHY hasUser() AND NOT user(). user() on an unresolved guard would try the
 * remember cookie as a side effect of building a response. hasUser() only
 * reports what this request already resolved (VerifyTenantHint resolves it
 * on every web and api request).
 *
 * The value always names the USER'S OWN tenant, never the incoming cookie's:
 * a renewal can only ever repeat what the session itself proves.
 */
final class RenewTenantHint
{
    public function __construct(private readonly TenantHint $hint) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $guard = auth('staff');
        if (! $guard instanceof SessionGuard || ! $guard->hasUser()) {
            return $response;
        }

        $user = $guard->user();
        if ($user instanceof User) {
            $response->headers->setCookie($this->hint->cookie($user->tenantId()));
        }

        return $response;
    }
}
