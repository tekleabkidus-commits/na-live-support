<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\Auth\Sessions\RememberLimit;
use App\Support\Auth\Sessions\SessionLifetimePolicy;
use App\Support\Auth\Sessions\SessionRegistry;
use App\Support\Auth\Sessions\SessionRevoker;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * FR-11's timeouts, and FR-12's "last active" column, on every authenticated
 * request.
 *
 * Runs after the session is loaded and the principal resolved, because both
 * decisions need the user. Its two jobs are deliberately in this order:
 *
 *   1. EXPIRE if either clock has run out — an expired session must not be
 *      refreshed by the very request that discovers it has expired.
 *   2. TOUCH otherwise, which is what makes the idle clock roll and what the
 *      devices screen reads as "last active".
 *
 * Reversing them would make every session immortal: touch-then-check always sees
 * a session that was active a millisecond ago.
 *
 * WHAT COUNTS AS ACTIVITY (owner's ruling given through the advisor,
 * 2026-12-29, docs/ANSWERS-FROM-DOC-AUTHOR.md; FR-11 itself is silent): only a
 * request a PERSON caused. The inbox asks the server by itself all day — the
 * 30-second heartbeat, the status read, the sync poll, the socket
 * authorisation, list and thread refreshes after a live event. If those
 * touched the clock, an open and forgotten inbox would never be idle and only
 * the absolute limit would end it. They are CHECKED (job 1) and not TOUCHED
 * (job 2), so the idle session is ended by the very request that finds it.
 */
final class EnforceSessionLifetime
{
    /** Set to "1" by the page on a read that a live event or a timer caused. */
    public const BACKGROUND_HEADER = 'X-Background-Request';

    /** Routes only the page's own polling calls: heartbeat, status read, sync poll. */
    private const BACKGROUND_ROUTES = ['inbox.status.heartbeat', 'inbox.status', 'inbox.sync'];

    public function __construct(
        private readonly SessionLifetimePolicy $policy,
        private readonly SessionRegistry $registry,
        private readonly SessionRevoker $revoker,
        private readonly RememberLimit $remember,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('staff');

        if (! $user instanceof User || ! $request->hasSession()) {
            return $next($request);
        }

        $session = $request->session();
        $now = CarbonImmutable::now();

        $establishedAt = $this->timestamp($session->get(SessionLifetimePolicy::ESTABLISHED_AT));
        $lastActivityAt = $this->timestamp($session->get(SessionLifetimePolicy::LAST_ACTIVITY_AT));

        // FR-11: a session the remember cookie started for a request NOBODY
        // made is not a sign-in. It ends here like an idle one; "Remember me"
        // itself stays, for the person.
        $startedByThePage = $session->pull(RememberLimit::STARTED_BY_THE_PAGE) === true;
        $byThePage = self::askedByThePage($request);

        if ($startedByThePage || $this->policy->hasExpired($establishedAt, $lastActivityAt, $now)) {
            // FR-13: "Remember me" lives to the ABSOLUTE limit of the full
            // sign-in and not longer. It ends here — before any page is told —
            // when that limit is what expired; and it may start no new session
            // in the rest of this request unless it can still show a full
            // sign-in inside the limit (RememberLimit). An idle expiry leaves
            // a remember cookie that can show that able to sign in again.
            $guard = auth('staff');
            $since = $this->remember->since($request, $user);
            $backed = $since !== null && ! $this->policy->exceededAbsolute($since, $now);
            if (! $startedByThePage && $this->policy->exceededAbsolute($establishedAt, $now)) {
                $this->revoker->endRememberMe($user->tenantId(), $user->identifier());
            }
            // The rest of THIS request must not sign in again by the remember
            // cookie when the page asked by itself, or when the cookie cannot
            // show a full sign-in inside the limit.
            if (($byThePage || ! $backed) && $guard instanceof \Illuminate\Auth\SessionGuard) {
                $request->cookies->remove($guard->getRecallerName());
            }
            if (! $backed) {
                $this->remember->forget();
            }

            $this->registry->forget($user->tenantId(), $user->identifier(), $session->getId());
            $this->revoker->closeSockets($user->tenantId(), $user->identifier()); // the live connection ends with it

            // forgetUser, NOT logout() — the same fix S6 applied to
            // VerifyTenantHint::discard, rediscovered here the moment this
            // middleware was first WIRED: logout() cycles the remember token,
            // which SAVES the user with no tenant bound and turns every expiry
            // into a 500. Not cycling is also what FR-13 specifies — remember-me
            // lives to the ABSOLUTE limit by its own cookie lifetime, so an
            // idle expiry must leave it able to re-authenticate.
            if ($guard instanceof \Illuminate\Auth\SessionGuard) {
                $guard->forgetUser();
            }
            $session->invalidate();
            $session->regenerateToken();

            // FR-11's notice, written into the fresh post-invalidate session
            // and read by the login card's controller. Not flash() — a
            // language-switch reload of the login card must not eat the
            // notice; login itself destroys the session (SEC-04) and the flag
            // with it.
            $session->put('auth.session_expired', true);

            // FR-11's REDIRECT is issued HERE, not delegated to `auth:staff`
            // downstream — because there is no downstream. Step 13's FR-11
            // walk-through caught the executed order: Authenticate implements
            // the priority-listed AuthenticatesRequests contract, so the
            // SORTER hoists it ABOVE this group-appended middleware (S13's
            // bearer lesson, replayed on the web stack). Authenticate had
            // already passed on the not-yet-flushed session, and an expired
            // request rendered its page half-dead instead of redirecting.
            // A middleware must own its outcome, not assume its position.
            // redirect()->guest() stores the intended URL, which the card
            // reads back through SafeReturnUrl. The staff API surface takes
            // the JSON branch and falls through to C-10's 404 refusal at
            // tenant resolution, unchanged.
            if ($request->expectsJson()) {
                return $next($request);
            }

            return redirect()->guest('/login');
        }

        // FR-13: the absolute limit applies to EVERY session. A session the
        // remember cookie starts is stamped at that moment with the time of
        // the full sign-in (RememberLimit::stampRecalled). Any other session
        // that arrives with no stamp starts its clock the first time it is
        // seen. Never refreshed once set.
        if ($establishedAt === null) {
            $session->put(SessionLifetimePolicy::ESTABLISHED_AT, $now->toIso8601String());
        }

        // ONLY A PERSON'S ACTION IS ACTIVITY (ruling of 2026-12-29, see the
        // class comment). A request the page makes by itself was CHECKED
        // above like any other, and stops here: it moves neither the idle
        // clock nor the devices screen's "last active". The one exception is
        // a session with no activity mark yet — the clock must start.
        if ($lastActivityAt !== null && $byThePage) {
            return $next($request);
        }

        $session->put(SessionLifetimePolicy::LAST_ACTIVITY_AT, $now->toIso8601String());

        // Keeps the index's ordering honest, which is what FR-10's
        // oldest-first eviction and FR-12's "last active" both read.
        $this->registry->register($user->tenantId(), $user->identifier(), $session->getId(), $now);

        return $next($request);
    }

    /**
     * Is this a request the page made WITHOUT the person doing anything?
     *
     * Two ways to know. Routes that only ever serve the page's own polling
     * are listed. Reads that share a route with real actions (a list or
     * thread refresh after a live event or a timer) are marked by the page
     * with the header. A client that leaves the header out only keeps ITS
     * OWN session alive, exactly as before this rule — it gains nothing over
     * clicking — so the mark needs no protection.
     */
    public static function askedByThePage(Request $request): bool
    {
        return $request->headers->get(self::BACKGROUND_HEADER) === '1'
            || $request->routeIs(...self::BACKGROUND_ROUTES)
            || $request->is('broadcasting/auth');
    }

    private function timestamp(mixed $value): ?CarbonImmutable
    {
        return is_string($value) && $value !== '' ? CarbonImmutable::parse($value) : null;
    }
}
