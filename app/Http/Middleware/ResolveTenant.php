<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Problem\NotFoundCounter;
use App\Support\Tenancy\ResolutionSource;
use App\Support\Tenancy\RlsSession;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\TenantNotResolved;
use App\Support\Tenancy\TenantResolver;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Binding 1 of 4 — HTTP (Doc 01 T-05, FR-03).
 *
 * Declared per route group with the source it trusts:
 *
 *   ->middleware('tenant:staff_session')     staff web/API
 *   ->middleware('tenant:api_key')           public API
 *   ->middleware('tenant:telegram_bot_key')  Telegram webhook
 *   ->middleware('tenant:widget_key')        widget
 *   ->middleware('tenant:sms_gateway_key')   SMS DLR webhook
 *
 * THE SOURCE COMES FROM THE ROUTE, NOT THE REQUEST. A widget route can only ever
 * resolve a widget key; presenting an API key there resolves nothing. That removes
 * the whole class of confusion attacks where a credential valid for one surface is
 * replayed against another, and it means no code has to compare a channel name to a
 * literal (invariant N-20).
 *
 * WHERE THE CREDENTIAL IS READ FROM. For key paths, the `Authorization: Bearer` or
 * `X-Tenant-Key` header — the credential itself, which is client-supplied by
 * definition and is the one thing that legitimately is. What is NEVER read is a
 * tenant id: the credential is a secret to be verified, not an assertion to be
 * trusted. FR-04 holds because the resolver has no path from request input to a
 * tenant id at all.
 *
 * The RLS session variable is set here, immediately after binding, and cleared in a
 * `finally` — both layers move together or the request fails.
 */
final class ResolveTenant
{
    /**
     * Where the resolved tenant_keys row id is stashed for key-based paths
     * (Doc 02 FR-21). The widget surface needs to know WHICH key resolved the
     * request — the key is the widget's identity — and the resolver already
     * pays for that answer; this hands it to the controller/guard without a
     * second lookup. Same pattern as ResolveBearerTenant::TOKEN_ID_ATTRIBUTE.
     * Null-for-session paths is implicit: the attribute is simply never set.
     */
    public const KEY_ID_ATTRIBUTE = 'resolved_tenant_key_id';

    public function __construct(
        private readonly TenantResolver $resolver,
        private readonly TenantContext $context,
        private readonly RlsSession $rls,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string $source = 'staff_session'): Response
    {
        $resolutionSource = ResolutionSource::tryFrom($source)
            ?? throw new \LogicException(sprintf(
                'Route declares tenant source "%s", which is not one of the six FR-03 paths. The set is '
                .'closed by specification; adding one is an ADR, not a route change.',
                $source,
            ));

        $resolved = $resolutionSource === ResolutionSource::StaffSession
            ? $this->resolver->resolveStaff($request)
            : $this->resolver->resolveKey($resolutionSource, $this->presentedCredential($request, $resolutionSource));

        // C-14: honour an inbound correlation id so a trace spans the caller and us,
        // but only if it is a well-formed uuid — an unvalidated value would let a
        // caller poison the log stream of every job this request spawns.
        $correlationId = $this->inboundCorrelationId($request);

        if ($resolved->keyId !== null) {
            $request->attributes->set(self::KEY_ID_ATTRIBUTE, $resolved->keyId);
        }

        $this->context->bind($resolved->tenantId, $resolved->source, $correlationId);
        $this->rls->set($resolved->tenantId);

        try {
            $response = $next($request);
            NotFoundCounter::count($request, $response); // C-10, while the company is still bound

            return $response;
        } finally {
            // R-01/EC-01. Under Octane this connection outlives the request, so the
            // clear is not tidiness — it is the control that stops the next request
            // on this connection inheriting this tenant's visibility. In a `finally`
            // so an exception cannot skip it.
            $this->rls->clear();
            $this->context->clear();
        }
    }

    private function presentedCredential(Request $request, ResolutionSource $source): string
    {
        $bearer = $request->bearerToken();

        if (is_string($bearer) && $bearer !== '') {
            return $bearer;
        }

        $header = $request->header('X-Tenant-Key');

        if (is_string($header) && $header !== '') {
            return $header;
        }

        throw TenantNotResolved::forSource($source);
    }

    private function inboundCorrelationId(Request $request): ?string
    {
        $candidate = $request->header('X-Correlation-Id');

        if (! is_string($candidate)) {
            return null;
        }

        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $candidate) === 1
            ? $candidate
            : null;
    }
}
