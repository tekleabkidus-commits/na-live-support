<?php

declare(strict_types=1);

namespace App\Domain\Settings;

use App\Domain\Modules\ModuleCatalog;
use App\Domain\Modules\ModuleGate;
use App\Models\User;
use App\Support\Rbac\CapabilityMapProvider;
use App\Support\Settings\LocalTime;
use App\Support\Settings\SettingsRegistry;
use App\Support\Settings\SettingsRepository;
use App\Support\Values\Scalar;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\DB;

/**
 * One group of settings as the page draws it: every key the same six-part row (Doc 16 FR-08,
 * Doc 01 T-04; B6-S11 J03), and the ways to the editors that other documents own.
 *
 * @phpstan-import-type Row from SettingsCatalog
 */
final class SettingsPage
{
    /** group => [text key, route] in the order they are shown. The route's own permission decides who sees the row. */
    private const LINKS = [
        'general' => [['hours', 'workflow.hours'], ['organization', 'org.screens.organization']],
        'security' => [['roles', 'rbac.screens.roles'], ['people', 'staff.screens.index']],
        'tickets' => [['sla', 'workflow.sla'], ['csat', 'workflow.csat'], ['rules', 'workflow.rules']],
        'routing' => [['organization', 'org.screens.organization']],
        'channels' => [['bots', 'telegram.screens.bots'], ['widgets', 'widgets.screens.index']],
        'ai' => [['persona', 'ai.backoffice.persona'], ['thresholds', 'ai.backoffice.thresholds'], ['guardrails', 'ai.backoffice.guardrails'], ['providers', 'ai.backoffice.providers'], ['kb', 'kb.ui.manager']],
        'sms' => [['sms_templates', 'sms.screens.templates'], ['sms_gateways', 'sms.screens.gateways']],
    ];

    /** Where a group's menu row leads when it is not a page of rows. */
    private const PLACES = [
        'hours' => 'workflow.hours',
        'languages' => 'settings.languages.page',
        'notifications' => 'settings.notifications.page',
        'flags' => 'settings.flags.page',
        'branding' => 'branding.page',
        'transfer' => 'settings.transfer.page',
    ];

    private const NEW_FOR_DAYS = 45;

    public function __construct(
        private readonly SettingsCatalog $catalog,
        private readonly SettingsRegistry $registry,
        private readonly SettingsRepository $settings,
        private readonly SettingValue $words,
        private readonly LocalTime $time,
        private readonly CapabilityMapProvider $maps,
        private readonly ModuleCatalog $modules,
        private readonly ModuleGate $gate,
        private readonly Router $router,
    ) {}

    /** @return list<array{group: string, label: string, href: string, away: bool}> the menu, in FR-08's order, without rows this person may not open */
    public function menu(User $user): array
    {
        $rows = [];
        $reads = $this->maps->mapFor($user)->allows('settings.view');
        foreach (SettingsCatalog::GROUPS as $group) {
            $route = self::PLACES[$group] ?? null;
            $href = $route === null ? ($reads ? '/admin/settings/'.$group : null) : $this->way($route, $user);
            if ($href !== null) {
                $rows[] = ['group' => $group, 'label' => (string) __('settings.group.'.$group), 'href' => $href, 'away' => $group === 'hours'];
            }
        }

        return $rows;
    }

    /** @return array{rows: list<array<string, mixed>>, links: list<array{label: string, body: string, href: string}>} */
    public function group(string $group, User $user): array
    {
        $links = [];
        foreach (self::LINKS[$group] ?? [] as [$text, $route]) {
            $href = $this->way($route, $user);
            if ($href !== null) {
                $links[] = ['label' => (string) __('settings.link.'.$text), 'body' => (string) __('settings.link.'.$text.'_body'), 'href' => $href];
            }
        }

        $rows = $this->catalog->group($group);
        if ($group === 'ai') {
            $rows[] = $this->catalog->find('quota.ai_tokens_per_day'); // FR-08: one key on two pages, the bar stands under Quotas
        }

        return ['rows' => $this->rows($rows), 'links' => $links];
    }

    /**
     * @param  list<Row>  $entries
     * @return list<array<string, mixed>>
     */
    public function rows(array $entries): array
    {
        $values = $this->settings->all();
        $changes = $this->changes();
        $today = DB::selectOne('SELECT current_date AS d');
        $today = is_object($today) && is_string($today->d ?? null) ? $today->d : date('Y-m-d');

        return array_map(function (array $row) use ($values, $changes, $today): array {
            $key = $row['key'];
            $value = $values[$key] ?? null;
            $change = $changes[$key] ?? null;
            $default = $this->registry->default($key);
            $secret = $row['type'] === 'encrypted-string';

            return [
                'key' => $key,
                'group' => $row['group'],
                'label' => (string) __("setting.{$key}.label"),
                'help' => (string) __("setting.{$key}.help"),
                'control' => $row['control'],
                'unit' => $row['unit'] === null ? null : (string) __('settings.unit.'.$row['unit']),
                'min' => $row['min'], 'max' => $row['max'],
                'choices' => $this->choices($row),
                'value' => $secret ? null : $value,
                'said' => $this->words->say($row, $value),
                'default' => $secret ? null : $default,
                'default_said' => $secret ? null : $this->words->say($row, $default),
                'modified' => $change !== null && ($secret || $value !== $default),
                'overridden' => $change !== null,
                'version' => $change['version'] ?? null,
                'provenance' => $change === null ? null : ($change['name'] === null
                    ? (string) __('settings.screen.changed_system', ['time' => $this->time->stamp($change['at'])])
                    : (string) __('settings.screen.changed_by', ['person' => $change['name'], 'time' => $this->time->stamp($change['at'])])),
                'floor' => $this->floor($row),
                'editable' => $row['editable'],
                'high_risk' => $row['high_risk'],
                'typed' => $row['typed'],
                'counts' => $row['consequence'] !== null,
                'note' => $row['note'] === null ? null : (string) __('settings.note.'.$row['note']),
                'is_new' => $row['added'] !== null && $row['added'] >= date('Y-m-d', (int) strtotime($today.' -'.self::NEW_FOR_DAYS.' days')),
            ];
        }, $entries);
    }

    /**
     * ⌘K: a key found by its label, its description or its dotted name, in the person's language
     * and in English, because an engineer and a manager look for the same thing with other words
     * (FR-10, J02).
     *
     * @return array{found: int, groups: list<array{group: string, label: string, href: string, rows: list<array<string, mixed>>}>}
     */
    public function search(string $query, User $user): array
    {
        $words = array_filter(preg_split('/\s+/u', mb_strtolower(trim($query))) ?: []);
        if ($words === []) {
            return ['found' => 0, 'groups' => []];
        }
        $hits = array_values(array_filter($this->catalog->all(), static function (array $row) use ($words): bool {
            $key = $row['key'];
            $hay = mb_strtolower(implode(' ', [$key, __("setting.{$key}.label"), __("setting.{$key}.help"), __("setting.{$key}.label", [], 'en'), __("setting.{$key}.help", [], 'en')]));
            foreach ($words as $word) {
                if (! str_contains($hay, $word)) {
                    return false;
                }
            }

            return true;
        }));

        $groups = [];
        foreach ($this->rows($hits) as $i => $row) {
            ['group' => $group, 'key' => $key] = $hits[$i];
            $groups[$group] ??= ['group' => $group, 'label' => (string) __('settings.group.'.$group), 'href' => '/admin/settings/'.$group, 'rows' => []];
            $groups[$group]['rows'][] = $row + ['href' => '/admin/settings/'.$group.'#'.$key];
        }
        $found = count($hits);

        // The pages that are not rows are found by their name too: a switch, a page of the menu.
        foreach ($this->places($user) as $place) {
            if (array_filter($words, static fn (string $word): bool => ! str_contains($place['hay'], $word)) === []) {
                $groups[$place['group']] ??= ['group' => $place['group'], 'label' => (string) __('settings.group.'.$place['group']), 'href' => $place['href'], 'rows' => []];
                $groups[$place['group']]['rows'][] = ['key' => $place['key'], 'label' => $place['label'], 'help' => $place['help'], 'href' => $place['href'], 'place' => true];
                $found++;
            }
        }

        return ['found' => $found, 'groups' => array_values($groups)];
    }

    /** The address of a page, or null when this person may not open it or its module is off. */
    public function way(string $route, User $user): ?string
    {
        $found = $this->router->getRoutes()->getByName($route);
        if ($found === null) {
            return null;
        }
        foreach ($this->modules->modulesOfRoute($route) as $module) {
            if (! $this->gate->on($module)) {
                return null;
            }
        }
        foreach ($found->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'permission:') && ! $this->maps->mapFor($user)->allows(substr($middleware, 11))) {
                return null;
            }
        }

        return '/'.ltrim($found->uri(), '/');
    }

    /** @return list<array{group: string, key: string, label: string, help: string, href: string, hay: string}> */
    private function places(User $user): array
    {
        $places = [];
        $flags = $this->way('settings.flags.page', $user);
        foreach ($flags === null ? [] : $this->modules->modules() as $module) {
            $label = $this->modules->entry($module)['label_i18n_key'] ?? $module;
            $places[] = ['group' => 'flags', 'key' => $module, 'label' => (string) __($label), 'help' => '', 'href' => $flags.'#'.$module, 'hay' => mb_strtolower($module.' '.__($label).' '.__($label, [], 'en'))];
        }
        foreach ($this->menu($user) as $row) {
            if (! in_array($row['group'], SettingsCatalog::REGISTRY_GROUPS, true)) {
                $places[] = ['group' => $row['group'], 'key' => $row['group'], 'label' => $row['label'], 'help' => '', 'href' => $row['href'], 'hay' => mb_strtolower($row['label'].' '.__('settings.group.'.$row['group'], [], 'en'))];
            }
        }

        return $places;
    }

    /** @return array<string, array{version: int, at: string, name: ?string}> */
    private function changes(): array
    {
        $changes = [];
        /** @var object{key: string, version: int|string, at: string, name: ?string} $row */
        foreach (DB::table('tenant_settings as s')->leftJoin('users as u', 'u.id', '=', 's.updated_by')->get(['s.key', 's.version', DB::raw('s.updated_at::text AS at'), 'u.name']) as $row) {
            $changes[$row->key] = ['version' => (int) $row->version, 'at' => $row->at, 'name' => $row->name];
        }

        return $changes;
    }

    /** @param Row $row */
    private function floor(array $row): ?string
    {
        $limit = $row['floor'] === 'min' ? $row['min'] : ($row['floor'] === 'max' ? $row['max'] : null);

        return $limit === null ? null : (string) __('settings.screen.floor_'.$row['floor'], ['value' => $this->words->say($row, (int) $limit)]);
    }

    /**
     * @param  Row  $row
     * @return list<array{value: string, label: string}>|null
     */
    private function choices(array $row): ?array
    {
        if ($row['options'] !== []) {
            return array_map(fn (string $value): array => ['value' => $value, 'label' => $this->words->option($row['key'], $value)], $row['options']);
        }
        $named = static fn (string $table): array => array_values(DB::table($table)->when($table === 'sms_gateways', static fn ($q) => $q->whereNull('deleted_at'))->orderBy('name')->get(['id', 'name'])
            ->map(static fn (object $r): array => ['value' => Scalar::text($r->id ?? null), 'label' => Scalar::text($r->name ?? null)])->all());

        return match (true) {
            str_starts_with($row['control'], 'reference:') => $this->references(substr($row['control'], 10)),
            $row['control'] === 'roles' => array_values(DB::table('roles')->whereNull('deleted_at')->orderBy('name')->pluck('name')->map(static fn (mixed $name): array => ['value' => Scalar::text($name), 'label' => Scalar::text($name)])->all()),
            $row['control'] === 'calendar' => [['value' => '', 'label' => (string) __('settings.screen.none')], ...$named('business_calendars')],
            $row['control'] === 'gateway' => [['value' => '', 'label' => (string) __('settings.screen.none')], ...$named('sms_gateways')],
            $row['control'] === 'money' => $this->references('ref_currencies'),
            $row['control'] === 'lines_per_language' => array_map(static fn (string $code): array => ['value' => $code, 'label' => (string) __('ref.language.'.$code)], app(\App\Domain\Translations\Languages::class)->enabled()),
            $row['control'] === 'words_per_language' => array_map(static fn (string $code): array => ['value' => $code, 'label' => (string) __('ref.language.'.$code)], app(\App\Domain\Translations\Languages::class)->forCustomers()),
            default => null,
        };
    }

    /** @return list<array{value: string, label: string}> */
    private function references(string $table): array
    {
        if ($table === 'ref_languages') {
            return array_map(static fn (string $code): array => ['value' => $code, 'label' => (string) __('ref.language.'.$code)], app(\App\Domain\Translations\Languages::class)->enabled());
        }
        /** @var list<string> $codes */
        $codes = DB::table($table)->whereNull('deprecated_at')->orderBy('code')->pluck('code')->all();

        return array_map(fn (string $code): array => ['value' => $code, 'label' => $this->words->reference($table, $code)], $codes);
    }
}
