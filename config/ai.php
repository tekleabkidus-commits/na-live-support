<?php

declare(strict_types=1);

/*
|------------------------------------------------------------------------------
| AI provider infrastructure (Doc 09 FR-02, T-01; ADRs 0016/0018/0019)
|------------------------------------------------------------------------------
|
| PROVIDERS here are platform INFRASTRUCTURE (endpoints, vault key refs, the
| egress-proxy pin) — never operator content. Which provider/model serves
| which task TIER is per-tenant operator config: an ai_config_versions
| 'provider_routing' payload (published, versioned, zero-deploy — FR-02);
| `default_routing` below is the seed used when a tenant has none published.
|
| key_ref is a VAULT REFERENCE (C-13/SEC-01): resolved at call time from the
| environment (the A-19 interim — Doc 18's vault replaces resolution, not
| the seam). The key never lives in this file or the database.
*/

return [
    /*
    | The every-minute run of `conversations:ticketless-sweep` (a customer message without
    | a ticket goes through the classify door again; an earlier ticket that ended is opened
    | again or gets its successor; a responsible-gaming hand-over that stopped half-way is
    | finished). OFF by default: on a system that is
    | already live the first run could open tickets for the chats of the last 24 hours, so
    | a person runs it with --dry-run first, looks at the number, and then sets this to
    | true. The command by hand works with the switch off. It is config and not a tenant
    | setting because it switches a platform process for all companies at a deployment.
    */
    'ticketless_sweep' => [
        'scheduled' => (bool) env('TICKETLESS_SWEEP_SCHEDULED', false),
    ],

    'providers' => [
        'addis' => [
            'driver' => 'openai-compatible',
            'base_url' => env('ADDIS_AI_BASE_URL', 'https://api.addisassistant.com/v1'),
            // The vault reference resolves HERE (config is the one legal
            // env() site — larastan's rule; env is the A-19 interim vault).
            'key' => env('ADDIS_AI_API_KEY'),
            'proxy' => env('AI_EGRESS_PROXY', env('MEDIA_EGRESS_PROXY')),
        ],
        // ADR 0018: the local embeddings sidecar — in-cluster, no external
        // egress, no key; same OpenAI-compatible shape, so it is just
        // another provider to the seam.
        'local-embeddings' => [
            'driver' => 'openai-compatible',
            // Empty = there is no such service (ADR 0087): the knowledge base is then searched by words only.
            // Our own Docker stack has the container; the managed host has none until somebody sets this.
            'base_url' => env('AI_EMBEDDINGS_BASE_URL', laravel_cloud() ? '' : 'http://embeddings:8081/v1'),
            // Only when it stands at an address other machines can reach. A C-13 reference like the one above.
            'key' => env('AI_EMBEDDINGS_KEY') ?: null,
            'proxy' => null,
        ],
        // ADR 0088: reads receipt photos and voice messages. No provider is chosen, so it is empty and nothing is read.
        // Its host must also stand in config/egress.php and docker/egress-proxy/filter.
        'media' => [
            'driver' => 'openai-compatible',
            'base_url' => env('AI_MEDIA_BASE_URL', ''),
            'key' => env('AI_MEDIA_KEY'),
            'proxy' => env('AI_EGRESS_PROXY', env('MEDIA_EGRESS_PROXY')),
        ],
        // T-09: the deterministic record/replay driver CI runs against.
        'replay' => ['driver' => 'replay'],
        // Unit-test scripted driver.
        'fake' => ['driver' => 'fake'],
    ],

    'default_routing' => [
        'fast' => [['provider' => 'addis', 'model' => 'addis-አሌፍ-፩']],
        'strong' => [['provider' => 'addis', 'model' => 'addis-አሌፍ-፩']],
        'embeddings' => [['provider' => 'local-embeddings', 'model' => env('AI_EMBEDDINGS_MODEL', 'bge-m3')]],
        'image' => env('AI_MEDIA_BASE_URL') && env('AI_IMAGE_MODEL') ? [['provider' => 'media', 'model' => env('AI_IMAGE_MODEL')]] : [],
        'audio' => env('AI_MEDIA_BASE_URL') && env('AI_AUDIO_MODEL') ? [['provider' => 'media', 'model' => env('AI_AUDIO_MODEL')]] : [],
    ],

    // What goes to a provider that reads files, and what a voice message costs when the provider names no tokens (T-07).
    'media' => [
        'max_audio_seconds' => 300,
        'max_audio_bytes' => 20 * 1024 * 1024,
        'tokens_per_audio_second' => 10,
        // The answer to a customer waits this long for the reading of the file in the message, then goes on without it.
        'wait_seconds' => 45,
    ],

    // T-01 circuit breakers, per provider, PLATFORM scope (an outage is not
    // tenant-shaped): trip after `threshold` failures inside `window_s`,
    // stay open `cooldown_s`, then a probe closes or re-trips.
    'breaker' => [
        'threshold' => 5,
        'window_s' => 60,
        'cooldown_s' => 30,
    ],
];
