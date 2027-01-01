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

    /** Page => the permission of its route (routes/web.php). */
    private const TABS = [
        'bots' => 'telegram.bots.view',
        'connections' => 'telegram.connections.manage',
        'health' => 'telegram.health.view',
        'menu' => 'telegram.bots.manage',
        'templates' => 'telegram.bots.manage',
        'reply-window' => 'telegram.bots.manage',
    ];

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
            $map->allows('telegram.health.view') => '/admin/telegram/health',
            default => null,
        };

        return $href === null ? null : ['href' => $href, 'label' => (string) __('telegram.ui.nav')];
    }

    /**
     * The tabs between the Telegram pages (frames B6-S01…S06): those this person may open.
     *
     * @return list<array{key: string, href: string, label: string, active: bool}>
     */
    public function tabs(User $user, string $active): array
    {
        $map = $this->maps->mapFor($user);
        $tabs = [];
        foreach (self::TABS as $key => $permission) {
            if ($map->allows($permission)) {
                $tabs[] = ['key' => $key, 'href' => '/admin/telegram/'.$key, 'label' => (string) __('telegram.ui.tabs.'.$key), 'active' => $key === $active];
            }
        }

        return $tabs;
    }
}
