<?php

declare(strict_types=1);

namespace App\Support\Rbac;

use App\Domain\Modules\ModuleGate;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * The Backoffice menu's Telegram row (Doc 05 §8). Every Backoffice page draws the
 * menu, so this rides Inertia's shared props instead of each controller. It carries
 * the finished link or nothing: a person without a Telegram key gets no row, and the
 * payload never names a permission (Doc 03 T-04).
 */
final class TelegramNav
{
    /** The pages whose shells draw the menu. */
    private const PAGES = ['admin', 'admin/*', 'conversations/*'];

    public function __construct(private readonly CapabilityMapProvider $maps, private readonly ModuleGate $modules) {}

    /** @return array{href: string, label: string}|null */
    public function for(Request $request): ?array
    {
        $user = $request->is(...self::PAGES) ? $request->user('staff') : null;
        if (! $user instanceof User || ! $this->modules->on('telegram.enabled')) {
            return null; // Doc 16 FR-12: a module that is off is not in the menu
        }

        $map = $this->maps->mapFor($user);
        $href = match (true) {
            $map->allows('telegram.bots.view') => '/admin/telegram/bots',
            $map->allows('telegram.connections.manage') => '/admin/telegram/connections',
            default => null,
        };

        return $href === null ? null : ['href' => $href, 'label' => (string) __('telegram.ui.nav')];
    }
}
