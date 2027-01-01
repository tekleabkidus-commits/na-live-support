<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Foundation\Tenancy\ReadOnlyDoors;
use App\Domain\Foundation\Tenancy\TenantState;
use App\Domain\Modules\ModuleOffAnswer;
use App\Domain\Translations\TextHits;
use App\Models\Tenant;
use App\Support\Problem\ErrorCode;
use App\Support\Problem\ProblemDetails;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * The FR-05 / AC-08 suspended-tenant matrix, in one place (Doc 01 FR-05, EC-03).
 *
 * AC-08 requires every entry surface — staff login, API, webhook, widget, DLR — to
 * behave "exactly per FR-05". The only way that is true rather than aspirational is
 * if one piece of code makes the decision for all five, from the state enum's own
 * methods. Five surfaces each with their own opinion is five chances to get
 * suspension subtly wrong, and the failure mode is an operator who has stopped
 * paying still sending messages to players.
 *
 * The asymmetry that matters, and the reason this is a matrix rather than a boolean:
 *
 *   suspended + inbound   → ACCEPTED and queued. Nothing is lost (US-02, BR-05).
 *   suspended + outbound  → REFUSED. The operator must not appear to be operating.
 *   suspended + staff     → REFUSED, session invalidated on the next request (EC-03).
 *
 * Declared as `tenant.state:inbound` or `tenant.state:outbound` or
 * `tenant.state:staff` so the route says which side of that asymmetry it is on.
 */
final class EnforceTenantState
{
    /** In the fresh session of somebody who was just signed out: why (read by ShareStanding). */
    public const CLOSED_STATE = 'auth.tenant_closed';

    public function __construct(
        private readonly TenantContext $context,
        private readonly ReadOnlyDoors $doors,
        private readonly ModuleOffAnswer $modules,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string $surface): Response
    {
        $tenant = $this->tenant();
        $state = $tenant->state();

        $permitted = match ($surface) {
            'staff' => $state->allowsStaffLogin(),
            'inbound' => $state->acceptsInboundTraffic(),
            'outbound' => $state->allowsOutboundSends(),
            default => throw new \LogicException(sprintf(
                'Unknown tenant-state surface "%s". Expected staff, inbound or outbound — the three '
                .'sides of FR-05\'s matrix.',
                $surface,
            )),
        };

        if (! $permitted) {
            if ($surface === 'staff') {
                $this->endSession($request, $state);

                // EC-03: a page shows the sign-in card with the banner, not a problem document.
                if (! $request->expectsJson() && ! $request->is('api/*')) {
                    return redirect('/login');
                }
            }

            return ProblemDetails::response(
                code: ErrorCode::TenantStateForbidden,
                status: 403,
                detail: __('foundation.tenant.state_forbidden', ['state' => __('foundation.tenant.state_name.'.$state->value)]),
                extra: [
                    // §8/§9: a suspended tenant shows a non-dismissable banner. The
                    // API contract carries the i18n key so every surface renders the
                    // same message in the user's language, and no copy is hardcoded
                    // (N-03).
                    'banner_i18n_key' => $state->requiresBanner() ? $state->bannerI18nKey() : null,
                    'tenant_state' => $state->value,
                ],
            );
        }

        // FS-03. Both surfaces a company itself acts on: its staff, and its machines with their keys.
        if ($surface !== 'inbound') {
            $readOnly = $tenant->getAttribute('read_only_since') !== null;
            $request->attributes->set(ReadOnlyDoors::HEADER, $readOnly);

            if ($readOnly && $this->doors->refuses($request)) {
                // In the reader's language: on the staff API that is applied only after this middleware.
                return app(ApplyUserLocale::class)->handle($request, fn (): Response => $this->doors->answer());
            }
        }

        // Doc 16 FR-12: every company door passes here, so a module that is off is off everywhere.
        $answer = $this->modules->for($request) ?? $next($request);
        app(TextHits::class)->hold(); // which texts were reached, while the company is still bound (Doc 16 US-07)

        return $answer;
    }

    /**
     * EC-03: "session invalidated, banner login screen". "Remember me" goes too, or the sign-in
     * page would let the browser straight back in and the two pages would send it in a circle.
     */
    private function endSession(Request $request, TenantState $state): void
    {
        $guard = auth('staff');

        if (! $request->hasSession() || ! $guard instanceof SessionGuard) {
            return;
        }

        $guard->forgetUser(); // not logout(): that saves the person's row (see EnforceSessionLifetime)
        $request->cookies->remove($guard->getRecallerName());
        Cookie::queue(Cookie::forget($guard->getRecallerName()));
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $request->session()->put(self::CLOSED_STATE, $state->value);
    }

    private function tenant(): Tenant
    {
        // The context is bound by ResolveTenant, which ran first and already knows
        // the state — but re-reading it here means a suspension that lands between
        // resolution and this check still takes effect, and EC-03's "next request"
        // guarantee does not depend on ordering luck.
        return Tenant::query()->findOrFail($this->context->tenantId());
    }
}
