<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * One client address, chosen by the edge and not by the client (Doc 02 FR-04, ADR 0029).
 *
 * When EVERY caller is trusted — the only possible setting on Laravel Cloud — the
 * framework reads the FIRST address in X-Forwarded-For. The Cloudflare edge ADDS to that
 * header instead of replacing it, so the first address is whatever the visitor typed:
 * login throttling and the per-role login allowlist could be walked past with one header.
 *
 * CF-Connecting-IP is written by the edge itself. Without it, the LAST address in the
 * chain is used: possibly a machine of the platform, never the visitor's own claim.
 */
final class UseEdgeClientAddress
{
    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        if (config('trustedproxy.edge_client_address') === true) {
            $chain = array_map(trim(...), explode(',', (string) $request->headers->get('X-Forwarded-For')));
            $address = (string) $request->headers->get('CF-Connecting-IP', end($chain));

            filter_var($address, FILTER_VALIDATE_IP) !== false
                ? $request->headers->set('X-Forwarded-For', $address)
                : $request->headers->remove('X-Forwarded-For');
        }

        return $next($request);
    }
}
