<?php

declare(strict_types=1);

/*
|------------------------------------------------------------------------------
| Whose X-Forwarded-* headers are believed (Doc 02 SEC-06, Doc 18 FR-12, ADR 0029)
|------------------------------------------------------------------------------
|
| On Laravel Cloud the app can only be reached through the platform's own edge, whose
| addresses change and are not published, so the caller is believed there — decided by
| LARAVEL_CLOUD, which the platform sets, never by a setting someone can type.
| Everywhere else: nobody, unless TRUSTED_PROXIES names a proxy.
|
|   - Only literal IP addresses survive in TRUSTED_PROXIES. `*`, `REMOTE_ADDR` and CIDR
|     ranges are dropped, because each of them means "believe whoever is calling".
|   - The value is never null. A null makes the framework's TrustProxies trust everyone
|     whenever the Host header ends in .on-forge.com or .on-vapor.com, and the Host
|     header belongs to the client.
|
| Which headers are believed is bootstrap/app.php: the client address and the scheme.
*/

return [
    'proxies' => laravel_cloud() ? '*' : array_values(array_filter(
        array_map(trim(...), explode(',', (string) env('TRUSTED_PROXIES', ''))),
        static fn (string $address): bool => filter_var($address, FILTER_VALIDATE_IP) !== false,
    )),

    // See App\Http\Middleware\UseEdgeClientAddress.
    'edge_client_address' => laravel_cloud(),
];
