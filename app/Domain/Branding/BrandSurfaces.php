<?php

declare(strict_types=1);

namespace App\Domain\Branding;

use App\Domain\Branding\Checks\ThemeChecks;
use App\Domain\Modules\ModuleGate;
use App\Domain\Settings\SettingsPage;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Everything a look touches, as the eight tiles of the inventory (Doc 16 FR-02; B7-S17), and which of
 * them two looks draw differently (B7-S20). Three are edited here. Five belong to another page, and
 * their tile opens that page: no control stands in two places.
 *
 * @phpstan-import-type Payload from ThemePayload
 * @phpstan-import-type Report from ThemeChecks
 */
final class BrandSurfaces
{
    /** surface => the page that owns it (null: branding, with the group in `tab`) */
    private const ALL = [
        'chrome' => ['tab' => 'colors'], 'login' => ['tab' => 'login'], 'emails' => ['tab' => 'emails'], 'errors' => ['tab' => 'colors'],
        'widget' => ['route' => 'widgets.screens.index', 'module' => 'livechat.enabled'], 'telegram' => ['route' => 'telegram.screens.bots', 'module' => 'telegram.enabled'],
        'assistant' => ['route' => 'ai.backoffice.persona', 'module' => 'ai_chatbot.enabled'], 'documents' => ['route' => null, 'module' => null],
        'sms' => ['route' => 'sms.screens.gateways', 'module' => 'sms.enabled'],
    ];

    /** surface => the fields of a look that it draws */
    private const DRAWS = [
        'login' => ['product_name', 'company_name', 'logo_light', 'logo_dark', 'colors.primary', 'font', 'login.', 'copyright', 'links'],
        'chrome' => ['product_name', 'logo_light', 'logo_dark', 'favicon', 'colors.', 'font'],
        'emails' => ['product_name', 'company_name', 'logo_light', 'colors.primary', 'email.', 'copyright', 'links', 'senders.'],
        'errors' => ['product_name', 'logo_light', 'logo_dark', 'colors.', 'font', 'links'],
        'documents' => ['product_name', 'company_name', 'logo_light', 'copyright', 'colors.accent'],
        'widget' => ['colors.primary', 'links'],
    ];

    public function __construct(private readonly SettingsPage $pages, private readonly ModuleGate $gate) {}

    /**
     * @param  Report  $report
     * @return list<array{key: string, label: string, owner: string, href: ?string, tab: ?string, gap: ?array{text: string, stops: bool}, off: bool, note: string}>
     */
    public function tiles(array $report, User $viewer): array
    {
        $gaps = [];
        foreach (['failures' => true, 'warnings' => false] as $list => $stops) {
            foreach ($report[$list] as $finding) {
                $surface = match (true) {
                    $finding['tab'] === 'login', $finding['tab'] === 'links' => 'login',
                    $finding['tab'] === 'emails', $finding['tab'] === 'senders' => 'emails',
                    default => 'chrome',
                };
                $gaps[$surface] ??= ['text' => $finding['title'], 'stops' => $stops];
            }
        }
        $tiles = [];
        foreach (self::ALL as $key => $surface) {
            $module = $surface['module'] ?? null;
            $off = $module !== null && ! $this->gate->on($module);
            $tiles[] = [
                'key' => $key, 'label' => (string) __('branding.surface.'.$key), 'owner' => (string) __('branding.surface_owner.'.$key),
                'href' => isset($surface['route']) ? $this->pages->way($surface['route'], $viewer) : null, 'tab' => $surface['tab'] ?? null,
                'gap' => $gaps[$key] ?? null, 'off' => $off, 'note' => $this->note($key),
            ];
        }

        return $tiles;
    }

    /**
     * @param  list<string>  $changes  the fields that differ
     * @return array{differ: list<array{key: string, label: string, fields: string}>, same: list<string>}
     */
    public function compared(array $changes): array
    {
        $differ = $same = [];
        foreach (array_keys(self::ALL) as $key) {
            $fields = array_values(array_filter($changes, static function (string $path) use ($key): bool {
                foreach (self::DRAWS[$key] ?? [] as $start) {
                    if (str_starts_with($path, $start)) {
                        return true;
                    }
                }

                return false;
            }));
            if ($fields === []) {
                $same[] = (string) __('branding.surface.'.$key);
            } else {
                $differ[] = ['key' => $key, 'label' => (string) __('branding.surface.'.$key), 'fields' => ThemeWords::list($fields)];
            }
        }

        return ['differ' => $differ, 'same' => $same];
    }

    /** What stands on the tile of a surface that another page owns, counted and not described. */
    private function note(string $key): string
    {
        return match ($key) {
            'widget' => trans_choice('branding.surface_note.widget', $count = DB::table('widgets')->whereNull('deleted_at')->count(), ['count' => $count]),
            'telegram' => trans_choice('branding.surface_note.telegram', $count = DB::table('telegram_bots')->count(), ['count' => $count]),
            'sms' => trans_choice('branding.surface_note.sms', $count = DB::table('sms_gateways')->count(), ['count' => $count]),
            default => '',
        };
    }
}
