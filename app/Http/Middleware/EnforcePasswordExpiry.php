<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Auth\Password\PasswordExpiry;
use App\Models\User;
use App\Support\Problem\ErrorCode;
use App\Support\Problem\ProblemDetails;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * FR-15's max-age clause: an expired password confines its owner to the
 * surface where it can be changed (Doc 02 FR-15; auth.password.max_age_days,
 * default 0 = disabled).
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * CONFINEMENT, NOT LOCKOUT. The principal stays authenticated — their identity
 * is not in doubt, their credential is merely stale — so this runs AFTER the
 * guard and the tenant middleware (it needs both the user and the tenant's own
 * setting) and allows exactly three doors: the Security page (where the change
 * form lives), the change endpoint itself, and logout. Everything else answers
 * with one problem-details code the client can branch on to route the user.
 *
 * S10'S LESSON APPLIES VERBATIM: a policy proven with an injected clock while
 * its middleware hangs attached to nothing is a paper control. This class
 * ships wired into both staff surfaces in bootstrap/app.php + routes/api.php,
 * and PasswordPolicyTest's sabotage clause is "unwire it and two tests go
 * red", not a re-proof of date arithmetic.
 *
 * The comparison itself is PasswordExpiry's, shared with the Security page.
 * ─────────────────────────────────────────────────────────────────────────────
 */
final class EnforcePasswordExpiry
{
    /**
     * Route names an expired-password principal may still reach.
     */
    private const ALLOWED_ROUTES = [
        'auth.security.page',
        'auth.password.change',
        'auth.logout',
    ];

    public function __construct(private readonly PasswordExpiry $expiry) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('staff');

        if (! $user instanceof User) {
            return $next($request); // guests have no password to expire
        }

        if (in_array($request->route()?->getName(), self::ALLOWED_ROUTES, true)
            || ! $this->expiry->hasExpired($user, CarbonImmutable::now())) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return ProblemDetails::response(
                code: ErrorCode::PasswordExpired,
                status: 403,
                detail: (string) __('auth.password.expired_notice'),
            );
        }

        return redirect()->route('auth.security.page');
    }
}
