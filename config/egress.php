<?php

declare(strict_types=1);

/*
|------------------------------------------------------------------------------
| Where this platform may send data (Doc 04 SEC-03, CLAUDE.md §3, ADR 0008/0030)
|------------------------------------------------------------------------------
|
| `proxy` — Docker: docker/egress-proxy refuses every host that is not in its filter
|           file. Nothing below is consulted; the network is the control.
| `app`   — a managed host that cannot run the proxy: App\Support\Egress\EgressGuard
|           refuses instead, from the SAME list. tests/Security/EgressGuardTest compares
|           this file with docker/egress-proxy/filter, so one cannot drift from the other.
|
| Any other value counts as `app`: a typing mistake must not open the door.
*/

return [
    'mode' => env('EGRESS_MODE', laravel_cloud() ? 'app' : 'proxy'),

    // Exact host names, never a pattern. The value is what the host is FOR.
    'hosts' => [
        'api.telegram.org' => 'telegram',
        'eu.developer.attachmentav.com' => 'scanner',
        'api.pwnedpasswords.com' => 'passwords',
        'api.addisassistant.com' => 'ai',
        'api.geezsms.com' => 'sms',
    ],

    // Purposes that are switched off for the whole platform: their hosts are refused too.
    // The pilot runs without AI and SMS (owner ruling, ADR 0026), so that is the default.
    'off' => array_values(array_filter(array_map(trim(...), explode(',', (string) env('EGRESS_OFF', 'ai,sms'))))),

    // Mail leaves over SMTP, which no HTTP rule sees. Checked before every message.
    'smtp_hosts' => ['smtp.resend.com'],

    // Our own rented services. Each customer gets a different host name, so the exact name
    // comes from the settings — and must still belong to the provider named here.
    'services' => [
        'search' => ['host' => 'services.meilisearch.host', 'provider' => '.meilisearch.io'],
        // ADR 0087: our own embeddings service, run as a second application on the same host.
        'embeddings' => ['host' => 'ai.providers.local-embeddings.base_url', 'provider' => '.laravel.cloud'],
        'live' => ['host' => 'services.reverb.internal_host', 'provider' => '.laravel.cloud'],
        'storage' => ['host' => 'filesystems.disks.media.endpoint', 'provider' => '.r2.cloudflarestorage.com', 'bucket' => 'filesystems.disks.media.bucket'],
    ],
];
