<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Views;

use App\Domain\Inbox\ReadModels\ViewRecovery;
use App\Domain\Inbox\ReadModels\ViewZsets;
use App\Domain\Inbox\Realtime\ViewHash;
use App\Domain\Modules\ModuleGate;
use App\Models\User;

/**
 * The seven system views as ONE viewer has them now: the channel hash their current rights
 * derive (SEC-01) and the server's count (T-03). The page gets them when it opens, and again
 * with every catch-up — a hash minted under old rights stops working, so the new one must
 * arrive with the answer that brings the page back.
 */
final class SystemViewRail
{
    public function __construct(
        private readonly ViewHash $hashes,
        private readonly ViewVariants $variants,
        private readonly ViewZsets $zsets,
        private readonly ViewRecovery $recovery,
        private readonly ModuleGate $modules,
    ) {}

    /** @return list<array{key: string, hash: string, count: int}> */
    public function forViewer(User $user): array
    {
        $views = [];
        foreach ([...ViewHash::PER_USER_VIEWS, ...ViewHash::SHARED_VIEWS] as $view) {
            if ($view === 'sla_at_risk' && ! $this->modules->on('sla.enabled')) {
                continue; // Doc 16 FR-12: a module that is off has no surface
            }
            $zsetKey = $this->hashes->zsetKeyForViewer($view, $user);
            if (str_contains($zsetKey, ':scope:')) {
                // A-30: a narrower viewer reads their lazy variant — ensure
                // materializes it on first touch, then the projector patches it.
                [$base, $signature] = explode(':scope:', $zsetKey, 2);
                $zsetKey = $this->variants->ensure($base, $signature);
            } else {
                // FS-02 on the read: a count is never taken from a set the
                // cache lost — it is rebuilt from the database first.
                $this->recovery->ensureSystem($zsetKey, $view);
            }

            $views[] = [
                'key' => $view,
                'hash' => $this->hashes->forViewer($view, $user),
                'count' => $this->zsets->count($zsetKey),
            ];
        }

        return $views;
    }
}
