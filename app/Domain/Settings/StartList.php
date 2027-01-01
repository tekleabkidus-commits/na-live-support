<?php

declare(strict_types=1);

namespace App\Domain\Settings;

use App\Domain\Branding\ThemeStore;
use App\Domain\Modules\ModuleGate;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The first steps of a new company (Doc 16 §8 "fresh tenant"; B6-S11 J17). Each step is ticked
 * by what is really there, never by somebody saying so, and the list goes when all are done.
 */
final class StartList
{
    public function __construct(private readonly SettingsPage $page, private readonly ModuleGate $modules, private readonly ThemeStore $themes) {}

    /** @return list<array{key: string, label: string, done: bool, href: ?string}>|null null when nothing is left to do */
    public function for(User $user): ?array
    {
        $steps = [
            'place' => [DB::table('tenant_settings')->whereIn('key', ['tenant.company_name', 'tenant.display_timezone'])->exists(), '/admin/settings/general'],
        ];
        if ($this->modules->on('telegram.enabled')) {
            $steps['bot'] = [DB::table('telegram_bots')->where('status', 'active')->exists(), $this->page->way('telegram.screens.bots', $user)];
        }
        $steps['team'] = [DB::table('users')->whereNotNull('role_id')->whereNull('disabled_at')->count() > 1, $this->page->way('staff.screens.index', $user)];
        $steps['look'] = [$this->themes->live()['version'] > 1, $this->page->way('branding.page', $user)];

        $list = [];
        foreach ($steps as $key => [$done, $href]) {
            $list[] = ['key' => $key, 'label' => (string) __('settings.start.'.$key), 'done' => $done, 'href' => $done ? null : $href];
        }

        return array_filter($list, static fn (array $step): bool => ! $step['done']) === [] ? null : $list;
    }
}
