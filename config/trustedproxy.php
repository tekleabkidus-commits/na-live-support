<?php

declare(strict_types=1);

/*
|------------------------------------------------------------------------------
| Whose X-Forwarded-* headers are believed (Doc 02 SEC-06, Doc 18 FR-12, ADR 0024)
|------------------------------------------------------------------------------
|
| In production TLS ends at the edge container and the app hears plain HTTP from it
| over a private network. TRUSTED_PROXIES names that ONE container by exact address.
|
| Two rules, both enforced here rather than remembered:
|
|   - Only literal IP addresses survive. `*`, `REMOTE_ADDR` and CIDR ranges are
|     dropped, because each of them means "believe whoever is calling".
|   - The value is ALWAYS a list, never null. A null makes the framework's
|     TrustProxies trust everyone whenever the Host header ends in .on-forge.com or
|     .on-vapor.com, and the Host header belongs to the client.
|
| Which headers are believed is bootstrap/app.php: the client address and the scheme.
*/

return [
    'proxies' => array_values(array_filter(
        array_map(trim(...), explode(',', (string) env('TRUSTED_PROXIES', ''))),
        static fn (string $address): bool => filter_var($address, FILTER_VALIDATE_IP) !== false,
    )),
];
