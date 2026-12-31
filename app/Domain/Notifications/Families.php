<?php

declare(strict_types=1);

namespace App\Domain\Notifications;

use App\Support\Rbac\CapabilityMap;

/**
 * The rows of the preferences page and what belongs to each (registries/notification-families.php,
 * registries/notifications.php). A category that names no family is one by itself, so a module that
 * registers a new one gets its row without anybody drawing it (B6-S12 K11).
 *
 * @phpstan-type Family array{key: string, label: string, on: list<string>, needs: ?string, template: 'staff_notice'|'workspace_alert'}
 */
final class Families
{
    public const CHANNELS = ['in_app', 'email', 'sms'];

    /** @var array<string, Family>|null */
    private static ?array $families = null;

    /** @var array<string, string> category => family */
    private static array $of = [];

    /** @return array<string, Family> in the order they are shown */
    public static function all(): array
    {
        if (self::$families !== null) {
            return self::$families;
        }
        /** @var list<array{key: string, on: list<string>, needs: ?string, template: 'staff_notice'|'workspace_alert'}> $drawn */
        $drawn = require base_path('registries/notification-families.php');
        $families = [];
        foreach ($drawn as $family) {
            $families[$family['key']] = $family + ['label' => 'notifications.family.'.$family['key']];
        }
        /** @var list<array{category_key: string, family?: string, label_i18n_key: string, default_channels: list<string>}> $categories */
        $categories = require base_path('registries/notifications.php');
        foreach ($categories as $category) {
            $key = $category['family'] ?? $category['category_key'];
            self::$of[$category['category_key']] = $key;
            $families[$key] ??= [
                'key' => $key, 'label' => $category['label_i18n_key'], 'on' => array_values(array_intersect($category['default_channels'], ['in_app', 'email'])),
                'needs' => null, 'template' => 'staff_notice',
            ];
        }

        return self::$families = $families;
    }

    public static function of(string $category): string
    {
        self::all();

        return self::$of[$category] ?? $category;
    }

    public static function has(string $family): bool
    {
        return isset(self::all()[$family]);
    }

    /** @return array<string, Family> what can reach a person with these rights */
    public static function reaching(CapabilityMap $map): array
    {
        return array_filter(self::all(), static fn (array $f): bool => $f['needs'] === null || $map->allows($f['needs']));
    }
}
