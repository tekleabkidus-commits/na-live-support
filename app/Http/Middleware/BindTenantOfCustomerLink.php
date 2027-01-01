<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Sms\Rendering\LinkTarget;
use App\Domain\Sms\Rendering\ShortLink;
use App\Http\Controllers\CustomerPageController;
use App\Support\Problem\NotFoundCounter;
use App\Support\Tenancy\ResolutionSource;
use App\Support\Tenancy\RlsSession;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\TenantNotResolved;
use App\Support\Tenancy\TenantResolver;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Whose page is this link? (Doc 01 FR-03 / FR-04, ADR 0086) A customer who opens a link has no session and no key.
 * The company comes from the article the link names, through one narrow database function; nothing in the address
 * says a company, so nothing can be asked for another one (N-02).
 *
 * A broken signature, an unknown article and a company that is not active all get the same page, so an address
 * tells nobody which companies exist (C-10).
 */
final class BindTenantOfCustomerLink
{
    public const TARGET = 'customer_link_target';

    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    public function __construct(
        private readonly TenantResolver $resolver,
        private readonly TenantContext $context,
        private readonly RlsSession $rls,
    ) {}

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $this->answer($request, $next);
        NotFoundCounter::count($request, $response); // C-10

        return $response;
    }

    /** @param  Closure(Request): Response  $next */
    private function answer(Request $request, Closure $next): Response
    {
        $target = $this->target($request);
        $tenantId = $target === null ? null : $this->tenantOf($target->id);

        try {
            $resolved = $tenantId === null ? null : $this->resolver->resolveTrustedTenantId($tenantId, ResolutionSource::CustomerLink);
        } catch (TenantNotResolved) {
            $resolved = null;
        }
        if ($resolved === null || ! $resolved->state->allowsOutboundSends()) {
            return CustomerPageController::unknown($request);
        }

        $request->attributes->set(self::TARGET, $target);
        $this->context->bind($resolved->tenantId, $resolved->source);
        $this->rls->set($resolved->tenantId);

        try {
            return $next($request);
        } finally {
            $this->rls->clear();
            $this->context->clear();
        }
    }

    private function target(Request $request): ?LinkTarget
    {
        $reference = $request->route('reference');
        if (is_string($reference)) {
            return ShortLink::read($reference);
        }
        $articleId = $request->route('articleId');

        return is_string($articleId) && preg_match(self::UUID, $articleId) === 1 ? new LinkTarget('kb_article', $articleId) : null;
    }

    private function tenantOf(string $articleId): ?string
    {
        /** @var list<object{tenant_id: string|null}> $rows */
        $rows = DB::select('SELECT resolve_kb_article_tenant(?::uuid) AS tenant_id', [$articleId]);

        return $rows[0]->tenant_id ?? null;
    }
}
