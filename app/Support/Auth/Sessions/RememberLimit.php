<?php

declare(strict_types=1);

namespace App\Support\Auth\Sessions;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

/**
 * Doc 02 FR-13: "Remember me" extends only the cookie lifetime, to the
 * absolute limit — it never starts the absolute limit again.
 *
 * The absolute limit (FR-11) counts from the FULL sign-in: password, and 2FA
 * where it is owed. Two things hold that:
 *
 *  - the remember cookie is issued with a life of `auth.session.absolute_hours`
 *    (the framework's own default is far longer);
 *  - beside it travels a second cookie that says WHEN the full sign-in
 *    happened. It is encrypted with the application key like every other
 *    cookie, so a client can neither read nor move the time. A session that
 *    "Remember me" starts takes that time as its own beginning; a remember
 *    cookie that arrives without it signs nobody in
 *    (stampRecalled, then EnforceSessionLifetime).
 */
final class RememberLimit
{
    public const COOKIE = 'na_remember_since';

    /** Session mark: the remember cookie started this session for a request nobody made (EnforceSessionLifetime ends it). */
    public const STARTED_BY_THE_PAGE = 'auth.remember_started_by_the_page';

    public function __construct(private readonly SessionLifetimePolicy $policy) {}

    /**
     * Complete a remembered sign-in: authentication has just fully succeeded.
     * The tenant must be bound (the limit is a tenant setting).
     */
    public function signIn(User $user): void
    {
        $minutes = $this->policy->absoluteHours() * 60;

        $guard = auth('staff');
        if ($guard instanceof SessionGuard) {
            $guard->setRememberDuration($minutes);
        }
        $guard->login($user, true);

        Cookie::queue(cookie(
            name: self::COOKIE,
            value: $user->tenantId().'|'.$user->identifier().'|'.CarbonImmutable::now()->getTimestamp(),
            minutes: $minutes,
            secure: true,
            httpOnly: true,
            sameSite: 'lax',
        ));
    }

    /** When the full sign-in behind this request's remember cookie happened; null when it cannot be shown. */
    public function since(Request $request, User $user): ?CarbonImmutable
    {
        $value = $request->cookie(self::COOKIE);
        if (! is_string($value)) {
            return null;
        }

        $parts = explode('|', $value);
        if (count($parts) !== 3 || ! hash_equals($user->identifier(), $parts[1]) || ! ctype_digit($parts[2])) {
            return null;
        }

        $since = CarbonImmutable::createFromTimestampUTC((int) $parts[2]);

        // A time in the future was not written by signIn().
        return $since->greaterThan(CarbonImmutable::now()) ? null : $since;
    }

    /**
     * The remember cookie has just started a session (the guard's Login event,
     * FortifyServiceProvider). That session begins when the FULL sign-in
     * happened — and when that cannot be shown it begins at the start of time,
     * so the lifetime check that follows ends it at once.
     */
    public function stampRecalled(Request $request, User $user): void
    {
        if (! $request->hasSession()) {
            return;
        }

        // FR-11: the remember cookie answers a PERSON. A request the page made
        // by itself must not start a session; this one is ended at once.
        if (\App\Http\Middleware\EnforceSessionLifetime::askedByThePage($request)) {
            $request->session()->put(self::STARTED_BY_THE_PAGE, true);
        }

        $since = $this->since($request, $user) ?? CarbonImmutable::createFromTimestampUTC(0);
        $request->session()->put(SessionLifetimePolicy::ESTABLISHED_AT, $since->toIso8601String());
    }

    /**
     * Whose "Remember me" this browser holds — read from the sign-in-time
     * cookie, which needs no session and no tenant hint. Used by sign-out when
     * nobody is signed in any more.
     *
     * @return array{tenant_id: string, user_id: string}|null
     */
    public function owner(Request $request): ?array
    {
        $value = $request->cookie(self::COOKIE);
        $parts = is_string($value) ? explode('|', $value) : [];

        return count($parts) === 3 && $parts[0] !== '' && $parts[1] !== ''
            ? ['tenant_id' => $parts[0], 'user_id' => $parts[1]]
            : null;
    }

    /** The token inside this request's remember cookie, or null. */
    public function presentedToken(Request $request): ?string
    {
        $guard = auth('staff');
        $value = $guard instanceof SessionGuard ? $request->cookies->get($guard->getRecallerName()) : null;
        if (! is_string($value) || $value === '') {
            return null;
        }
        $recaller = new \Illuminate\Auth\Recaller($value);

        return $recaller->valid() ? $recaller->token() : null;
    }

    /** The browser drops both cookies of "Remember me". */
    public function forget(): void
    {
        Cookie::queue(Cookie::forget(self::COOKIE));

        $guard = auth('staff');
        if ($guard instanceof SessionGuard) {
            Cookie::queue(Cookie::forget($guard->getRecallerName()));
        }
    }
}
