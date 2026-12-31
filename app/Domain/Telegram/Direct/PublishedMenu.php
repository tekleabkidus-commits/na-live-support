<?php

declare(strict_types=1);

namespace App\Domain\Telegram\Direct;

use Illuminate\Support\Facades\DB;

/**
 * FR-27, the reading side: the menu a customer sees, and which target a pressed label means.
 *
 * A press on a reply keyboard arrives as the label itself, typed. So a label is looked up in the
 * menus of now first, and then in the versions before them: a phone keeps the old keyboard until
 * the bot sends a new one, and a press on it must not end as a question for the support team.
 */
final class PublishedMenu
{
    private const OLD_VERSIONS = 10;

    private const LONGEST_LABEL = 64;

    public function __construct(private readonly MenuDesigner $designer) {}

    /**
     * @param  list<string>  $chain  languages, best first
     * @return list<list<array{label: string, target_key: string}>>|null null: nothing is published
     */
    public function rows(string $botId, array $chain): ?array
    {
        $menus = $this->activeMenus($botId);
        foreach ($chain as $language) {
            if (! isset($menus[$language])) {
                continue;
            }
            $rows = self::rowsOf($this->designer->activeDefinition($menus[$language]) ?? [], $chain[0]);
            if ($rows !== []) {
                return $rows;
            }
        }

        return null;
    }

    /** The target key behind a typed text, or null when it is no button of this bot. */
    public function targetOf(string $botId, string $text): ?string
    {
        $wanted = self::normal($text);
        if ($wanted === '' || mb_strlen($wanted) > self::LONGEST_LABEL || str_contains($wanted, "\n")) {
            return null;
        }
        $menus = $this->activeMenus($botId);
        if ($menus === []) {
            return null;
        }
        foreach ($menus as $menuId) {
            $key = self::keyOf($this->designer->activeDefinition($menuId) ?? [], $wanted);
            if ($key !== null) {
                return $key;
            }
        }

        $older = DB::table('telegram_menu_versions')->whereIn('menu_id', array_values($menus))
            ->orderByDesc('created_at')->orderByDesc('id')->limit(self::OLD_VERSIONS)->pluck('definition');
        foreach ($older as $json) {
            $definition = is_string($json) ? json_decode($json, true) : null;
            $key = self::keyOf(is_array($definition) ? $definition : [], $wanted);
            if ($key !== null) {
                return $key;
            }
        }

        return null;
    }

    public function exists(string $botId): bool
    {
        return $this->activeMenus($botId) !== [];
    }

    /** @return array<string, string> language → menu id, published ones only */
    private function activeMenus(string $botId): array
    {
        /** @var array<string, string> */
        return DB::table('telegram_menus')->where('bot_id', $botId)->whereNotNull('active_version_id')
            ->orderBy('language')->pluck('id', 'language')->all();
    }

    /**
     * @param  array<mixed>  $definition
     * @return list<list<array{label: string, target_key: string}>>
     */
    private static function rowsOf(array $definition, string $language): array
    {
        $rows = [];
        foreach (self::buttonsByRow($definition) as $buttons) {
            $row = [];
            foreach ($buttons as $button) {
                $label = $button['label_'.$language] ?? null;
                $label = is_string($label) && trim($label) !== '' ? $label : ($button['label'] ?? null);
                if (is_string($label) && trim($label) !== '' && is_string($button['target_key'] ?? null)) {
                    $row[] = ['label' => trim($label), 'target_key' => $button['target_key']];
                }
            }
            if ($row !== []) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /** @param array<mixed> $definition */
    private static function keyOf(array $definition, string $wanted): ?string
    {
        foreach (self::buttonsByRow($definition) as $buttons) {
            foreach ($buttons as $button) {
                foreach ($button as $field => $label) {
                    if (str_starts_with((string) $field, 'label') && is_string($label) && self::normal($label) === $wanted && is_string($button['target_key'] ?? null)) {
                        return $button['target_key'];
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param  array<mixed>  $definition
     * @return list<list<array<mixed>>>
     */
    private static function buttonsByRow(array $definition): array
    {
        $rows = [];
        foreach ($definition as $row) {
            $buttons = is_array($row) && is_array($row['buttons'] ?? null) ? array_values(array_filter($row['buttons'], 'is_array')) : [];
            $rows[] = $buttons;
        }

        return $rows;
    }

    private static function normal(string $label): string
    {
        return mb_strtolower(trim((string) preg_replace('/[ \t]+/u', ' ', $label)));
    }
}
