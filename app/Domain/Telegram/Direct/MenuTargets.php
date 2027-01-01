<?php

declare(strict_types=1);

namespace App\Domain\Telegram\Direct;

use App\Domain\Kb\Help\HelpContent;
use Illuminate\Support\Facades\DB;

/**
 * What a menu button can open (Doc 05 FR-27): the knowledge base, a form, the AI chat, a person, a link.
 *
 * SEC-05: a button carries a KEY and never the id of what it opens. The key is made from the target itself,
 * so one key means one target for ever. That is what makes a rollback exact: an old version opens what it
 * opened then, whatever the draft was changed to since.
 */
final class MenuTargets
{
    /** FR-27's five, as the screen offers them. The knowledge base is stored as one topic or one article (Doc 10 FR-19). */
    public const TYPES = ['kb_category', 'kb_article', 'form', 'ai_chat', 'human_handoff', 'url'];

    private const WITHOUT_REF = ['ai_chat', 'human_handoff'];

    public const MAX_URL = 1000;

    public function __construct(private readonly HelpContent $help) {}

    /** @param array{type: string, ref: string|null} $target */
    public function key(array $target): string
    {
        return 'm'.substr(hash('sha256', $target['type'].'|'.($target['ref'] ?? '')), 0, 15);
    }

    /**
     * What this company has to offer: topics and public articles that are published, and forms that are live.
     *
     * @return array{kb_category: list<array{ref: string, name: string, name_am: string|null}>, kb_article: list<array{ref: string, name: string, name_am: string|null}>, form: list<array{ref: string, name: string, name_am: string|null}>}
     */
    public function options(): array
    {
        $topics = $articles = [];
        foreach ($this->help->tree()['categories'] as $category) {
            $titles = [];
            foreach (is_array($category['articles'] ?? null) ? $category['articles'] : [] as $variant) {
                if (is_array($variant) && is_string($variant['article_id'] ?? null) && is_string($variant['language'] ?? null) && is_string($variant['title'] ?? null)) {
                    $titles[$variant['article_id']][$variant['language']] = $variant['title'];
                }
            }
            foreach ($titles as $id => $byLanguage) {
                $articles[] = self::option($id, $byLanguage);
            }
            if ($titles !== [] && is_string($category['id'] ?? null)) {
                $topics[] = self::option($category['id'], is_array($category['name'] ?? null) ? $category['name'] : []);
            }
        }

        $forms = DB::table('forms')->where('active', true)->whereNotNull('current_version_id')->orderBy('name')->get(['id', 'name'])
            ->map(static fn (object $form): array => ['ref' => self::text($form->id), 'name' => self::text($form->name), 'name_am' => null])->all();

        return ['kb_category' => $topics, 'kb_article' => $articles, 'form' => array_values($forms)];
    }

    /**
     * May this button go live? A target that is missing today would be a dead button from its first minute; one
     * that is taken away later is answered when the button is pressed (Doc 10 FR-19).
     *
     * @param  array{type: string, ref: string|null}|null  $target
     * @param  array<string, list<array{ref: string, name: string, name_am: string|null}>>  $options
     *
     * @throws WordingRefused
     */
    public function check(?array $target, array $options, string $label): void
    {
        $values = ['label' => $label];
        if ($target === null || ! in_array($target['type'], self::TYPES, true)) {
            throw new WordingRefused('menu_target_missing', 'rows', $values);
        }
        if (in_array($target['type'], self::WITHOUT_REF, true)) {
            return;
        }
        if ($target['ref'] === null) {
            throw new WordingRefused('menu_target_missing', 'rows', $values);
        }
        if ($target['type'] === 'url') {
            self::checkUrl($target['ref'], $values);

            return;
        }
        if (! in_array($target['ref'], array_column($options[$target['type']] ?? [], 'ref'), true)) {
            throw new WordingRefused('menu_target_gone', 'rows', $values);
        }
    }

    /**
     * @param  mixed  $raw  what a client sent or a draft holds
     * @return array{type: string, ref: string|null}|null
     */
    public static function clean(mixed $raw): ?array
    {
        $type = is_array($raw) ? ($raw['type'] ?? null) : null;
        if (! is_string($type) || ! in_array($type, self::TYPES, true)) {
            return null;
        }
        $ref = trim(TypedText::of($raw['ref'] ?? null));

        return ['type' => $type, 'ref' => $ref === '' || in_array($type, self::WITHOUT_REF, true) ? null : $ref];
    }

    /** @param array<string, string|int> $values */
    private static function checkUrl(string $url, array $values): void
    {
        if (! self::isWebAddress($url)) {
            throw new WordingRefused('menu_url', 'rows', $values);
        }
    }

    /** https alone: the address goes to a customer's phone under the company's name. The bot asks this too (SEC-05). */
    public static function isWebAddress(string $url): bool
    {
        $parts = parse_url($url);

        return $parts !== false && ($parts['scheme'] ?? '') === 'https' && str_contains($parts['host'] ?? '', '.')
            && ! isset($parts['user']) && preg_match('/\s/', $url) !== 1 && mb_strlen($url) <= self::MAX_URL;
    }

    /**
     * @param  array<array-key, mixed>  $names  language => name
     * @return array{ref: string, name: string, name_am: string|null}
     */
    private static function option(string $ref, array $names): array
    {
        $names = array_filter($names, static fn (mixed $name): bool => is_string($name) && trim($name) !== '');
        $name = $names['en'] ?? (array_values($names)[0] ?? $ref);

        return ['ref' => $ref, 'name' => self::text($name), 'name_am' => isset($names['am']) ? self::text($names['am']) : null];
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
