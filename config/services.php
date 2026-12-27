<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Reverb (server-to-server)
    |--------------------------------------------------------------------------
    |
    | REVERB_HOST is the address a BROWSER dials. Server-side calls into Reverb's
    | HTTP API — such as Doc 02 T-04's socket termination — need the internal
    | address instead, which in the container stack is the service name. Doc 18
    | sets these per environment.
    |
    */

    'reverb' => [
        'internal_host' => env('REVERB_INTERNAL_HOST', 'reverb'),
        'internal_port' => env('REVERB_INTERNAL_PORT', '8080'),
    ],

    /*
    | Doc 02 T-08 / ADR 0006. The MMDB city database GeoIpResolver reads —
    | in-process, never a network call. Unset/empty means "no database", which
    | is a sanctioned posture: the resolver returns null with a named metric
    | and device rows store IP only (FS-04). Doc 18 owns delivering the real
    | GeoLite2 file and its weekly refresh; tests point this at the synthetic
    | stub in fixtures/geoip (relative paths resolve against base_path()).
    */
    'geoip' => [
        'database' => env('GEOIP_DATABASE_PATH', ''),
    ],

    /*
    | Doc 02 T-09 / FR-15. The k-anonymity breached-password range API. The
    | checker sends a 5-hex-char SHA-1 prefix and nothing else — never the
    | password, never its full hash (asserted by BreachCheckTest on the request
    | itself). Production egress goes through the Doc 18 egress proxy with its
    | per-destination allowlist; tests fake the client and never dial out.
    | Empty base_url means "no endpoint configured", which fails open with the
    | named metric exactly like a timeout (NFR-04, FS-03).
    */
    'breach_check' => [
        'base_url' => env('BREACH_CHECK_BASE_URL', 'https://api.pwnedpasswords.com'),
        'timeout_seconds' => 0.5, // T-09's 500 ms, not tunable per tenant
        // Doc 18 FR-13: production has no route to the internet except the egress
        // proxy. Unset (local/CI) keeps the direct client the tests fake.
        'egress_proxy' => env('BREACH_CHECK_EGRESS_PROXY'),
    ],

    /*
    | Doc 07 T-04 (S07 step 6): Meilisearch — running substrate since S0,
    | FIRST indexed here. The master key lives server-side ONLY; the search
    | proxy is the one path (SEC-02) and no client-facing key exists at all.
    */
    'meilisearch' => [
        'host' => env('MEILISEARCH_HOST', 'http://meilisearch:7700'),
        'key' => env('MEILISEARCH_KEY', 'local_master_key'),
    ],

];
