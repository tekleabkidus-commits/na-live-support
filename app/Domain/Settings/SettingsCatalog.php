<?php

declare(strict_types=1);

namespace App\Domain\Settings;

use App\Support\Settings\SettingsRegistry;
use App\Support\Settings\SettingType;

/**
 * The settings pages as data (Doc 16 FR-08, T-04): which group a key belongs to, which control
 * fits its type, which floor the platform holds. Every key of registry #2 is placed here, also
 * one that is registered next month by another document: what the entry does not say in its
 * optional `ui` is worked out from its name, its type and its validation rule. No page is
 * written for a key.
 *
 * @phpstan-type Row array{key: string, group: string, order: int, type: string, control: string, unit: ?string, min: ?float, max: ?float, options: list<string>, floor: ?string, editable: bool, high_risk: bool, added: ?string, note: ?string, consequence: ?string, typed: ?string}
 */
final class SettingsCatalog
{
    /** The groups in the order of FR-08. A group without keys of its own is a page of another kind. */
    public const GROUPS = [
        'general', 'hours', 'languages', 'security', 'files', 'tickets', 'routing', 'channels', 'ai',
        'sms', 'notifications', 'quotas', 'flags', 'branding', 'transfer',
    ];

    /** The groups that are drawn from the registry. */
    public const REGISTRY_GROUPS = ['general', 'security', 'files', 'tickets', 'routing', 'channels', 'ai', 'sms', 'notifications', 'quotas'];

    /** First match wins: the start of a key's name => its group. */
    private const PLACES = [
        'auth.' => 'security', 'rbac.' => 'security', 'privacy.' => 'security', 'audit.' => 'security', 'compliance.' => 'security',
        'media.' => 'files', 'retention.' => 'files',
        'tickets.' => 'tickets', 'csat.' => 'tickets', 'sla.' => 'tickets', 'automation.' => 'tickets', 'forms.' => 'tickets',
        'routing.' => 'routing', 'inbox.' => 'routing', 'org.' => 'routing',
        'telegram.' => 'channels', 'widget.' => 'channels', 'messaging.' => 'channels', 'conversations.' => 'channels',
        'ai.' => 'ai', 'kb.' => 'ai',
        'sms.' => 'sms',
        'notifications.' => 'notifications', 'notify.' => 'notifications',
        'quota.' => 'quotas', 'reports.' => 'quotas',
    ];

    /** The end of a key's name => the unit of its number. */
    private const UNITS = [
        'minutes' => 'minutes', '_min' => 'minutes', 'hours' => 'hours', 'days' => 'days', 'months' => 'months', 'seconds' => 'seconds',
        'per_second' => 'per_second', 'per_minute' => 'per_minute', 'per_hour' => 'per_hour', 'per_day' => 'per_day',
        '_mb' => 'mb', '_gb' => 'gb', '_pct' => 'percent', 'percent' => 'percent', 'permille' => 'permille',
    ];

    public function __construct(private readonly SettingsRegistry $registry) {}

    /** @return list<Row> every key, in the order of its group's page */
    public function all(): array
    {
        $rows = array_map($this->row(...), $this->registry->keys(), array_keys($this->registry->keys()));
        usort($rows, static fn (array $a, array $b): int => [array_search($a['group'], self::GROUPS, true), $a['order']] <=> [array_search($b['group'], self::GROUPS, true), $b['order']]);

        return $rows;
    }

    /** @return list<Row> */
    public function group(string $group): array
    {
        return array_values(array_filter($this->all(), static fn (array $row): bool => $row['group'] === $group));
    }

    /** @return Row */
    public function find(string $key): array
    {
        return $this->row($key, (int) array_search($key, $this->registry->keys(), true));
    }

    /** @return Row */
    private function row(string $key, int $position): array
    {
        $definition = $this->registry->definition($key);
        $ui = $this->registry->ui($key);
        $rules = self::rules($definition['validation']);
        $group = $ui['group'] ?? self::placeOf($key);
        $options = isset($rules['in']) ? explode(',', $rules['in']) : [];

        return [
            'key' => $key,
            'group' => $group,
            'order' => $ui['order'] ?? 1000 + $position,
            'type' => $definition['type']->value,
            'control' => $ui['control'] ?? self::controlOf($definition['type'], $rules, $options),
            'unit' => $ui['unit'] ?? ($definition['type'] === SettingType::Int ? self::unitOf($key) : null),
            'min' => isset($rules['min']) && is_numeric($rules['min']) ? (float) $rules['min'] : null,
            'max' => isset($rules['max']) && is_numeric($rules['max']) ? (float) $rules['max'] : null,
            'options' => $options,
            'floor' => $ui['floor'] ?? null,
            'editable' => $definition['tenant_editable'],
            // FR-10: Doc 03's high-risk class. Everything about signing in and rights belongs to it.
            'high_risk' => $ui['high_risk'] ?? ($group === 'security'),
            'added' => $ui['added'] ?? null,
            'note' => $ui['note'] ?? null,
            'consequence' => $ui['consequence'] ?? null,
            'typed' => $ui['typed'] ?? null,
        ];
    }

    private static function placeOf(string $key): string
    {
        foreach (self::PLACES as $start => $group) {
            if (str_starts_with($key, $start)) {
                return $group;
            }
        }

        return 'general';
    }

    /**
     * @param  array<string, string>  $rules
     * @param  list<string>  $options
     */
    private static function controlOf(SettingType $type, array $rules, array $options): string
    {
        return match (true) {
            $type === SettingType::Bool => 'toggle',
            $type->isSecret() => 'secret',
            $options !== [] => count($options) <= 3 ? 'segments' : 'select',
            isset($rules['exists']) => 'reference:'.explode(',', $rules['exists'])[0],
            $type === SettingType::Json => 'structure',
            $type === SettingType::Int => 'number',
            default => 'text',
        };
    }

    private static function unitOf(string $key): ?string
    {
        foreach (self::UNITS as $end => $unit) {
            if (str_ends_with($key, $end)) {
                return $unit;
            }
        }

        return null;
    }

    /** @return array<string, string> */
    private static function rules(string $validation): array
    {
        $rules = [];
        foreach (explode('|', $validation) as $rule) {
            [$name, $value] = [...explode(':', $rule, 2), ''];
            $rules[$name] = $value;
        }

        return $rules;
    }
}
