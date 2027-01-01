<?php

declare(strict_types=1);

namespace App\Domain\Translations;

use App\Support\Values\Scalar;
use Illuminate\Translation\MessageSelector;

/**
 * What a company's own wording must keep (Doc 16 SEC-05, T-03; B6-S14 N06, N08): the same
 * placeholders as the shipped text, no tags where the key takes plain text, and forms for one
 * and many where the shipped text has them. The answer is a key of `translations.refusal`.
 */
final class TextRules
{
    public const LONGEST = 4000;

    /** Keys that take bold and links. Everything else is plain text, and is escaped when it is shown. */
    private const RICH = ['emails.body.'];

    private const ALLOWED_TAGS = ['b', 'strong', 'i', 'em', 'a', 'br'];

    /** Regulated words have one door with a right of its own (Doc 09, ai.guardrails.edit): not this table's. */
    private const GUARDED = ['ai.rg.', 'ai.disclosure.'];

    public static function isGuarded(string $key): bool
    {
        foreach (self::GUARDED as $start) {
            if (str_starts_with($key, $start)) {
                return true;
            }
        }

        return false;
    }

    public static function isRich(string $key): bool
    {
        foreach (self::RICH as $start) {
            if (str_starts_with($key, $start)) {
                return true;
            }
        }

        return false;
    }

    /** @return array{0: string, 1: array<string, string>}|null */
    public function refusal(string $key, string $shipped, string $value): ?array
    {
        if (self::isGuarded($key)) {
            return ['guarded', []];
        }
        if (trim($value) === '') {
            return ['empty', []];
        }
        if (mb_strlen($value) > self::LONGEST) {
            return ['too_long', ['limit' => number_format(self::LONGEST)]];
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1 || ! mb_check_encoding($value, 'UTF-8')) {
            return ['characters', []];
        }
        $markup = $this->markup($key, $value);
        if ($markup !== null) {
            return $markup;
        }

        $needs = self::placeholders($shipped);
        $has = self::placeholders($value);
        if (($lost = array_diff($needs, $has)) !== []) {
            return ['placeholder_lost', ['name' => implode(', ', $lost)]];
        }
        if (($new = array_diff($has, $needs)) !== []) {
            return ['placeholder_new', ['name' => implode(', ', $new)]];
        }

        return $this->forms($shipped, $value);
    }

    /** @return list<string> ":name" and "{{name}}" as they are written, each once */
    public static function placeholders(string $text): array
    {
        preg_match_all('/(?<![\w:]):([a-z][a-z0-9_]*)|\{\{\s*(\w+)\s*\}\}/', $text, $found, PREG_SET_ORDER);
        $names = array_map(static fn (array $m): string => ($m[1] ?? '') !== '' ? ':'.$m[1] : '{{'.($m[2] ?? '').'}}', $found);

        return array_values(array_unique($names));
    }

    /** @return array{0: string, 1: array<string, string>}|null */
    private function markup(string $key, string $value): ?array
    {
        if (preg_match_all('#</?\s*([a-zA-Z][a-zA-Z0-9]*)[^>]*>#', $value, $tags) === 0) {
            return null;
        }
        if (! self::isRich($key)) {
            return ['markup', []];
        }
        foreach ($tags[1] as $i => $tag) {
            if (! in_array(strtolower($tag), self::ALLOWED_TAGS, true)) {
                return ['tag', ['tag' => strtolower($tag)]];
            }
            $whole = $tags[0][$i];
            $isLink = strtolower($tag) === 'a' && ! str_starts_with($whole, '</');
            if ($isLink ? preg_match('#^<a href="https://[^"\s<>]+">$#', $whole) !== 1 : preg_match('#^</?[a-zA-Z]+\s*/?>$#', $whole) !== 1) {
                return [$isLink ? 'link' : 'tag', ['tag' => strtolower($tag)]];
            }
        }

        return null;
    }

    /** @return array{0: string, 1: array<string, string>}|null */
    private function forms(string $shipped, string $value): ?array
    {
        $counted = str_contains($shipped, '|');
        if (! $counted) {
            return str_contains($value, '|') && preg_match('/^\s*(\{\d+\}|\[\d+,(\d+|\*)\])/', $value) === 1 ? ['forms_unexpected', []] : null;
        }
        $selector = new MessageSelector;
        foreach ([0, 1, 2, 5, 100] as $number) {
            $wanted = Scalar::text($selector->choose($shipped, $number, 'en'));
            $given = Scalar::text($selector->choose($value, $number, 'en'));
            if (trim($wanted) !== '' && (trim($given) === '' || str_contains($given, '|') || preg_match('/^\s*(\{\d+\}|\[\d+,)/', $given) === 1)) {
                return ['forms', ['number' => (string) $number]];
            }
        }

        return null;
    }
}
