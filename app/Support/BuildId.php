<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Foundation\Vite;

/**
 * Doc 07 FR-30 — which page files this server hands out: APP_BUILD_ID when it is set, else a hash of the built
 * manifest, else "dev". It changes exactly when the page files change; a server-only release disturbs nobody.
 *
 * Read at every request that needs it, never remembered: a worker lives longer than a request (Octane).
 */
final class BuildId
{
    public function __construct(private readonly Vite $vite) {}

    public function current(): string
    {
        $set = config('app.build_id');

        return is_string($set) && $set !== '' ? $set : ($this->vite->manifestHash() ?? 'dev');
    }
}
