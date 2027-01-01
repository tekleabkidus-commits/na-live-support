<?php

declare(strict_types=1);

namespace App\Domain\Telegram\Direct;

use App\Support\Tenancy\TenantContext;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The menu designer's work for one bot (Doc 05 FR-27, US-06; frames E01–E06): read, save the draft, publish,
 * restore. MenuDesigner owns the published menu and its cache; this class owns the draft and the rules that
 * a menu has to meet before customers see it.
 *
 * ONE LAYOUT, A LABEL FOR EACH LANGUAGE (ADR 0080): a bot has one menu, kept in the English row of
 * `telegram_menus`. Each button carries `label` and `label_am`, and a missing Amharic label falls back to English (C-08).
 *
 * The draft names what a button opens; the published version names only the key of it (SEC-05). So
 * nothing done to a draft can change the live menu.
 *
 * @phpstan-type Target array{type: string, ref: string|null}
 * @phpstan-type Button array{label: string, label_am: string|null, target: Target|null}
 * @phpstan-type Row array{row: int, buttons: list<Button>}
 */
final class MenuEditor
{
    /** The row that holds a bot's menu; its version history is one. */
    public const LANGUAGE = 'en';

    /** Telegram shows a longer label cut off, in the button and in the list. */
    public const MAX_LABEL = 64;

    public const MAX_NOTE = 80;

    /** The history shows the newest ones; an older version can still be restored by its number. */
    private const HISTORY = 20;

    public function __construct(
        private readonly MenuDesigner $designer,
        private readonly MenuTargets $targets,
        private readonly TenantContext $context,
    ) {}

    /**
     * What the screen shows: the draft, or the live menu when nobody has changed it since.
     *
     * @return array{rows: list<Row>, live: list<Row>, has_draft: bool, seen: string, versions: list<array{version: int, note: string|null, by: string|null, at: string, buttons: int, live: bool}>}
     */
    public function state(string $botId): array
    {
        $menu = DB::table('telegram_menus')->where('bot_id', $botId)->where('language', self::LANGUAGE)
            ->first(['id', 'draft', 'active_version_id']);
        if ($menu === null) {
            return ['rows' => [], 'live' => [], 'has_draft' => false, 'seen' => self::seen(null), 'versions' => []];
        }

        $known = $this->knownTargets($botId);
        $menuId = self::string($menu->id);
        $versions = DB::table('telegram_menu_versions as v')->leftJoin('users as u', 'u.id', '=', 'v.published_by')
            ->where('v.menu_id', $menuId)
            ->orderByRaw('(v.id = ?) DESC NULLS LAST, v.version DESC', [$menu->active_version_id])
            ->limit(self::HISTORY)->get(['v.id', 'v.version', 'v.note', 'v.created_at', 'v.definition', 'u.name as by']);

        $live = [];
        $history = [];
        foreach ($versions as $v) {
            $rows = $this->decode($v->definition, $known);
            $isLive = $v->id === $menu->active_version_id;
            if ($isLive) {
                $live = $rows;
            }
            $history[] = [
                'version' => is_numeric($v->version) ? (int) $v->version : 0,
                'note' => is_string($v->note) ? $v->note : null,
                'by' => is_string($v->by) ? $v->by : null,
                'at' => self::string($v->created_at),
                'buttons' => self::count($rows),
                'live' => $isLive,
            ];
        }
        usort($history, static fn (array $a, array $b): int => $b['version'] <=> $a['version']);

        return [
            'rows' => $menu->draft === null ? $live : $this->decode($menu->draft, $known),
            'live' => $live,
            'has_draft' => $menu->draft !== null,
            'seen' => self::seen($menu),
            'versions' => $history,
        ];
    }

    /**
     * Keep the work, change nothing for customers. A draft may be unfinished, but FR-27's limits hold for it too.
     *
     * @param  array<array-key, mixed>  $raw  the rows as the client sent them
     *
     * @throws WordingRefused
     */
    public function saveDraft(string $botId, array $raw, ?string $seen): void
    {
        $rows = $this->clean($raw);

        DB::transaction(function () use ($botId, $rows, $seen): void {
            $this->writeDraft($this->locked($botId, $seen), $rows);
        });
    }

    /**
     * Publish exactly what the admin is looking at. The draft ends with it: draft and live menu are now the same.
     *
     * @param  array<array-key, mixed>  $raw
     *
     * @throws WordingRefused
     */
    public function publish(string $botId, string $publishedBy, array $raw, ?string $seen, ?string $note): int
    {
        $rows = array_values(array_filter($this->clean($raw), static fn (array $row): bool => $row['buttons'] !== []));
        $this->assertComplete($rows);

        return DB::transaction(function () use ($botId, $publishedBy, $rows, $seen, $note): int {
            $menuId = $this->locked($botId, $seen);

            $definition = [];
            foreach ($rows as $i => $row) {
                $buttons = [];
                foreach ($row['buttons'] as $button) {
                    /** @var Target $target assertComplete() refused a button without one */
                    $target = $button['target'];
                    $key = $this->targets->key($target);
                    $this->designer->bindTarget($botId, $key, $target['type'], $target['ref']);
                    $buttons[] = ['label' => $button['label'], 'label_am' => $button['label_am'], 'target_key' => $key];
                }
                $definition[] = ['row' => $i + 1, 'buttons' => $buttons];
            }

            $version = $this->designer->publish($menuId, $publishedBy, $definition, $note);
            $this->writeDraft($menuId, null);

            return $version;
        });
    }

    /**
     * FR-27's instant rollback. A saved draft stays: restoring what customers see must not throw away
     * what somebody is working on.
     *
     * @throws WordingRefused
     */
    public function restore(string $botId, int $version, ?string $seen): void
    {
        DB::transaction(function () use ($botId, $version, $seen): void {
            $menuId = $this->locked($botId, $seen);
            try {
                $this->designer->rollback($menuId, $version);
            } catch (DomainException) {
                throw new WordingRefused('menu_no_version', 'version');
            }
        });
    }

    /**
     * E06 "start from suggestions": the first topics of the company's own help centre, and always a person.
     *
     * @param  array<string, list<array{ref: string, name: string, name_am: string|null}>>  $options
     * @return list<Row>
     */
    public function suggestions(array $options): array
    {
        $buttons = array_map(static fn (array $topic): array => [
            'label' => mb_substr($topic['name'], 0, self::MAX_LABEL),
            'label_am' => $topic['name_am'] === null ? null : mb_substr($topic['name_am'], 0, self::MAX_LABEL),
            'target' => ['type' => 'kb_category', 'ref' => $topic['ref']],
        ], array_slice($options['kb_category'] ?? [], 0, 4));

        foreach (['ai_chat', 'human_handoff'] as $type) {
            $buttons[] = [
                'label' => self::string(trans('telegram.shipped.menu_'.$type, [], 'en')),
                'label_am' => self::string(trans('telegram.shipped.menu_'.$type, [], 'am')),
                'target' => ['type' => $type, 'ref' => null],
            ];
        }

        $rows = [];
        foreach (array_chunk($buttons, 2) as $i => $pair) {
            $rows[] = ['row' => $i + 1, 'buttons' => $pair];
        }

        return $rows;
    }

    /** @param list<Row> $rows */
    public static function count(array $rows): int
    {
        return array_sum(array_map(static fn (array $row): int => count($row['buttons']), $rows));
    }

    /**
     * How many buttons customers of the second language would read in English.
     *
     * @param  list<Row>  $rows
     */
    public static function untranslated(array $rows): int
    {
        return count(array_filter(array_merge(...array_column($rows, 'buttons')), static fn (array $button): bool => $button['label_am'] === null));
    }

    /**
     * @param  list<Row>  $rows
     *
     * @throws WordingRefused
     */
    private function assertComplete(array $rows): void
    {
        if ($rows === []) {
            throw new WordingRefused('menu_empty', 'rows');
        }

        $options = $this->targets->options();
        $used = [];
        foreach ($rows as $row) {
            foreach ($row['buttons'] as $button) {
                if ($button['label'] === '') {
                    throw new WordingRefused('menu_label_missing', 'rows', ['row' => $row['row']]);
                }
                $this->targets->check($button['target'], $options, $button['label']);
                // A pressed keyboard button comes back as its text, in the language of that phone: two with one text
                // could not be told apart (PublishedMenu::targetOf).
                $texts = [$button['label'], $button['label_am'] ?? $button['label']];
                foreach ($texts as $text) {
                    if (in_array(mb_strtolower($text), $used, true)) {
                        throw new WordingRefused('menu_label_twice', 'rows', ['label' => $text]);
                    }
                }
                $used = [...$used, ...array_map(mb_strtolower(...), $texts)];
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $raw
     * @return list<Row>
     *
     * @throws WordingRefused
     */
    private function clean(array $raw): array
    {
        $rows = [];
        foreach (array_values($raw) as $i => $row) {
            $buttons = [];
            foreach (is_array($row) && is_array($row['buttons'] ?? null) ? $row['buttons'] : [] as $button) {
                if (! is_array($button)) {
                    throw new WordingRefused('menu_label_missing', 'rows', ['row' => $i + 1]);
                }
                $am = self::label($button['label_am'] ?? null);
                $buttons[] = [
                    'label' => self::label($button['label'] ?? null),
                    'label_am' => $am === '' ? null : $am,
                    'target' => MenuTargets::clean($button['target'] ?? null),
                ];
            }
            $rows[] = ['row' => $i + 1, 'buttons' => $buttons];
        }

        if (count($rows) > MenuDesigner::MAX_BUTTONS || self::count($rows) > MenuDesigner::MAX_BUTTONS) {
            throw new WordingRefused('menu_too_many', 'rows', ['max' => MenuDesigner::MAX_BUTTONS]);
        }
        foreach ($rows as $row) {
            if (count($row['buttons']) > MenuDesigner::MAX_ROW) {
                throw new WordingRefused('menu_row_full', 'rows', ['row' => $row['row'], 'max' => MenuDesigner::MAX_ROW]);
            }
        }

        return $rows;
    }

    /** @throws WordingRefused */
    private static function label(mixed $raw): string
    {
        $label = trim((string) preg_replace('/\s+/u', ' ', TypedText::of($raw)));
        if (mb_strlen($label) > self::MAX_LABEL) {
            throw new WordingRefused('menu_label_long', 'rows', ['label' => mb_substr($label, 0, 20).'…', 'max' => self::MAX_LABEL]);
        }

        return $label;
    }

    /**
     * The bot's menu row, locked, and made when the bot has none yet.
     *
     * @throws WordingRefused when the page showed an older state than this
     */
    private function locked(string $botId, ?string $seen): string
    {
        DB::table('telegram_menus')->insertOrIgnore([
            'id' => (string) Str::uuid7(), 'tenant_id' => $this->context->tenantId(), 'bot_id' => $botId, 'language' => self::LANGUAGE,
        ]);
        $menu = DB::table('telegram_menus')->where('bot_id', $botId)->where('language', self::LANGUAGE)->lockForUpdate()
            ->first(['id', 'draft', 'active_version_id']);
        if ($seen !== null && ! hash_equals(self::seen($menu), $seen)) {
            throw WordingRefused::changedMeanwhile();
        }

        return self::string($menu?->id);
    }

    /** @param list<Row>|null $rows */
    private function writeDraft(string $menuId, ?array $rows): void
    {
        DB::table('telegram_menus')->where('id', $menuId)->update([
            'draft' => $rows === null ? null : json_encode($rows, JSON_THROW_ON_ERROR),
            'updated_at' => DB::raw('clock_timestamp()'),
        ]);
    }

    /** A fingerprint of what the page shows. Made from the content, so no clock can disagree about it (C-11). */
    private static function seen(?object $menu): string
    {
        return sha1(self::string($menu->active_version_id ?? null).'|'.self::string($menu->draft ?? null));
    }

    /**
     * @param  array<string, Target>  $known
     * @return list<Row>
     */
    private function decode(mixed $json, array $known): array
    {
        $rows = is_string($json) ? json_decode($json, true) : null;

        $out = [];
        foreach (is_array($rows) ? array_values($rows) : [] as $i => $row) {
            $buttons = [];
            foreach (is_array($row) && is_array($row['buttons'] ?? null) ? $row['buttons'] : [] as $button) {
                if (! is_array($button)) {
                    continue;
                }
                $am = self::string($button['label_am'] ?? null);
                $buttons[] = [
                    'label' => self::string($button['label'] ?? null),
                    'label_am' => $am === '' ? null : $am,
                    'target' => MenuTargets::clean($button['target'] ?? null) ?? $known[self::string($button['target_key'] ?? null)] ?? null,
                ];
            }
            $out[] = ['row' => $i + 1, 'buttons' => $buttons];
        }

        return $out;
    }

    /** @return array<string, Target> */
    private function knownTargets(string $botId): array
    {
        $known = [];
        foreach (DB::table('telegram_flow_targets')->where('bot_id', $botId)->get(['key', 'target_type', 'target_ref']) as $row) {
            $target = MenuTargets::clean(['type' => $row->target_type, 'ref' => $row->target_ref]);
            if ($target !== null) {
                $known[self::string($row->key)] = $target;
            }
        }

        return $known;
    }

    private static function string(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
