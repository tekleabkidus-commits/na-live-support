<?php

declare(strict_types=1);

namespace App\Support\Rbac;

use App\Domain\Modules\ModuleGate;
use App\Domain\Modules\StopControls;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * What every Backoffice menu needs to know from Doc 16: which rows are hidden because their
 * module is off (FR-12), the row of the settings, and the ◼ stop button with the number of
 * things that are stopped (AC-10). A row the person may not open is not sent (Doc 03 T-04).
 */
final class BackofficeNav
{
    private const PAGES = ['admin', 'admin/*', 'conversations/*'];

    /** Menu row => the module it belongs to. */
    private const ROWS = [
        'kb' => 'kb.enabled',
        'widgets' => 'livechat.enabled',
        'sms' => 'sms.enabled',
        'sms-settings' => 'sms.enabled',
        'rules' => 'automation.enabled',
        'sla' => 'sla.enabled',
        'csat' => 'surveys.enabled',
        'reports' => 'reports.enabled',
        'ai-persona' => 'ai_chatbot.enabled',
        'ai-thresholds' => 'ai_chatbot.enabled',
    ];

    public function __construct(
        private readonly CapabilityMapProvider $maps,
        private readonly ModuleGate $modules,
        private readonly StopControls $stops,
    ) {}

    /** @return array{off: list<string>, settings: ?array{href: string, label: string}, stops: ?array{href: string, label: string, active: int, active_label: ?string}}|null */
    public function for(Request $request): ?array
    {
        $user = $request->is(...self::PAGES) ? $request->user('staff') : null;
        if (! $user instanceof User) {
            return null;
        }
        $map = $this->maps->mapFor($user);

        return [
            'off' => array_keys(array_filter(self::ROWS, fn (string $module): bool => ! $this->modules->on($module))),
            'settings' => $map->allows('settings.view') ? ['href' => '/admin/settings', 'label' => (string) __('settings.nav')] : null,
            'stops' => $map->allows('features.toggle') || $map->allows('ai.killswitch') || $map->allows('settings.edit') ? $this->stopButton() : null,
        ];
    }

    /** @return array{href: string, label: string, active: int, active_label: ?string} */
    private function stopButton(): array
    {
        try {
            $active = $this->stops->active();
        } catch (Throwable $e) {
            // The number is a help, the button is the point: it is there when everything else is not.
            Log::warning('the number of stopped things could not be counted', ['exception' => $e::class]);
            $active = 0;
        }

        return [
            'href' => '/admin/settings/stops',
            'label' => (string) __('flags.nav.stops'),
            'active' => $active,
            'active_label' => $active === 0 ? null : trans_choice('flags.nav.stops_active', $active, ['count' => $active]),
        ];
    }
}
