<?php

declare(strict_types=1);

namespace App\Support\I18n;

/**
 * The made-up language of the hostile sweep (Doc 16 T-08, Doc 18 FR-01, Doc 19 FR-13): English
 * with accents, a third longer, with a word that runs from right to left in every longer text,
 * and between marks. A text on a page without the marks came from no language file; a text that
 * is cut had no room for a longer language. It is no language of the reference list, so no
 * company can see it or choose it: a test asks for it, and only on a test system
 * (Http\Middleware\SpeakTestLanguage).
 */
final class TestLanguage
{
    public const OPEN = '⟦';

    public const CLOSE = '⟧';

    private const ACCENTS = [
        'a' => 'á', 'c' => 'ç', 'e' => 'ë', 'i' => 'î', 'n' => 'ñ', 'o' => 'ö', 's' => 'š', 'u' => 'ú', 'y' => 'ý', 'z' => 'ž',
        'A' => 'Á', 'C' => 'Ç', 'E' => 'Ë', 'I' => 'Î', 'N' => 'Ñ', 'O' => 'Ö', 'S' => 'Š', 'U' => 'Ú', 'Y' => 'Ý', 'Z' => 'Ž',
    ];

    private const FILLER = ' łöñg lóñgër ëvëñ mörë łëttërš ðåñ yöü ëxpëçt ';

    private const RIGHT_TO_LEFT = ' שלום';

    /**
     * @param  string|array<mixed>  $line
     * @return string|array<mixed>
     */
    public static function say(string|array $line): string|array
    {
        if (is_array($line)) {
            return array_map(static fn (mixed $part): mixed => is_string($part) || is_array($part) ? self::say($part) : $part, $line);
        }
        // Without a word there is nothing to translate: "·", ":count", an address of the platform itself.
        if (preg_match('/\p{L}{2}/u', (string) preg_replace('/:\w+|\{\w+\}/', '', $line)) !== 1 || preg_match('#^(https?:|/)\S*$#', $line) === 1) {
            return $line;
        }

        return implode('|', array_map(self::one(...), explode('|', $line)));
    }

    private static function one(string $text): string
    {
        // A plural's range, a space around it, then the words.
        preg_match('/^(\s*(?:\{\d+\}|[\[\]][\d*]+,[\d*]+[\[\]])?\s*)(.*?)(\s*)$/su', $text, $m);
        $words = $m[2] ?? $text;
        $length = mb_strlen($words);
        $more = mb_substr(self::FILLER, 0, max(2, (int) ceil($length * ($length <= 20 ? 0.5 : 0.3))));
        // What the page fills in later, and tags, stay as they are.
        $said = preg_replace_callback('/(:\w+|\{\w+\}|<[^>]+>|&\w+;|https?:\S+)|[A-Za-z]/u', static fn (array $hit): string => isset($hit[1]) && $hit[1] !== '' ? $hit[0] : (self::ACCENTS[$hit[0]] ?? $hit[0]), $words);

        return ($m[1] ?? '').self::OPEN.$said.rtrim($more).($length >= 12 ? self::RIGHT_TO_LEFT : '').self::CLOSE.($m[3] ?? '');
    }
}
