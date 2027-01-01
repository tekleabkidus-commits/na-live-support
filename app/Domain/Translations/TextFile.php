<?php

declare(strict_types=1);

namespace App\Domain\Translations;

use RuntimeException;

/**
 * Texts for a translator, out and back in (Doc 16 T-03, AC-04; B6-S14 N06). A file is never
 * refused for one bad line: every line gets its own answer, the good ones can be used now and
 * the others go back with their reason. Exporting, changing nothing and importing again changes
 * nothing.
 *
 * A text that starts like a formula gets an apostrophe in the file, so a spreadsheet shows it
 * instead of running it; the import takes exactly that apostrophe off again.
 *
 * @phpstan-type Line array{row: int, key: string, verdict: 'ready'|'same'|'refused', text: string, reason: string}
 */
final class TextFile
{
    public const MOST_ROWS = 20000;

    public const MOST_BYTES = 8_000_000;

    private const BOM = "\xEF\xBB\xBF";

    public function __construct(private readonly ShippedTexts $shipped, private readonly TextOverrides $own, private readonly TextRules $rules) {}

    /**
     * @param  iterable<array{key: string, english: string, text: string}>  $rows
     * @param  resource  $out
     */
    public function write(iterable $rows, string $language, $out): int
    {
        fwrite($out, self::BOM);
        fputcsv($out, ['key', 'english', $language], escape: '');
        $count = 0;
        foreach ($rows as $row) {
            fputcsv($out, [$row['key'], self::shield($row['english']), self::shield($row['text'])], escape: '');
            $count++;
        }

        return $count;
    }

    /**
     * @return array{lines: list<Line>, texts: array<string, string>, counts: array{rows: int, ready: int, same: int, refused: int}}
     *
     * @throws RuntimeException with a key of `translations.file.refusal`: the file as a whole is not one of ours
     */
    public function read(string $path, string $language): array
    {
        $in = fopen($path, 'r');
        if ($in === false) {
            throw new RuntimeException('unreadable');
        }
        try {
            if (fread($in, 3) !== self::BOM) {
                rewind($in);
            }
            $head = fgetcsv($in, escape: '');
            $head = array_map(static fn (?string $name): string => strtolower(trim((string) $name)), is_array($head) ? $head : []);
            $keyAt = array_search('key', $head, true);
            if ($keyAt === false) {
                throw new RuntimeException('no_key_column');
            }
            $textAt = array_search(strtolower($language), $head, true);
            if ($textAt === false) {
                throw new RuntimeException('other_language');
            }

            return $this->lines($in, (int) $keyAt, (int) $textAt, $language);
        } finally {
            fclose($in);
        }
    }

    /**
     * @param  resource  $in
     * @return array{lines: list<Line>, texts: array<string, string>, counts: array{rows: int, ready: int, same: int, refused: int}}
     */
    private function lines($in, int $keyAt, int $textAt, string $language): array
    {
        $english = $this->shipped->in('en');
        $now = $this->own->in($language) + $this->shipped->in($language);
        $lines = $texts = [];
        $row = 1;
        while (($cells = fgetcsv($in, escape: '')) !== false) {
            $row++;
            if ($cells === [null]) {
                continue;
            }
            if (count($lines) >= self::MOST_ROWS) {
                throw new RuntimeException('too_many_rows');
            }
            $key = trim((string) ($cells[$keyAt] ?? ''));
            $text = self::unshield(str_replace("\r\n", "\n", trim((string) ($cells[$textAt] ?? ''))));
            [$verdict, $reason] = $this->verdict($key, $text, $english, $now, isset($texts[$key]));
            if ($verdict === 'ready') {
                $texts[$key] = $text;
            }
            $lines[] = ['row' => $row, 'key' => mb_substr($key, 0, 200), 'verdict' => $verdict, 'text' => $text, 'reason' => $reason];
        }
        $count = static fn (string $verdict): int => count(array_filter($lines, static fn (array $l): bool => $l['verdict'] === $verdict));

        return ['lines' => $lines, 'texts' => $texts, 'counts' => ['rows' => count($lines), 'ready' => $count('ready'), 'same' => $count('same'), 'refused' => $count('refused')]];
    }

    /**
     * @param  array<string, string>  $english
     * @param  array<string, string>  $now
     * @return array{0: 'ready'|'same'|'refused', 1: string}
     */
    private function verdict(string $key, string $text, array $english, array $now, bool $twice): array
    {
        if (! mb_check_encoding($key.$text, 'UTF-8')) {
            return self::refused('characters');
        }
        if (! isset($english[$key])) {
            return self::refused(str_starts_with($key, ShippedTexts::OWN_NAMESPACE.'.') ? 'own_namespace' : 'unknown_key');
        }
        if ($twice) {
            return self::refused('twice');
        }
        if ($text === '') {
            return ['same', (string) __('translations.file.left_empty')]; // an untouched line of the export: still missing, nothing to say
        }
        if (isset($now[$key]) && str_replace("\r\n", "\n", trim($now[$key])) === $text) {
            return ['same', (string) __('translations.file.same')];
        }
        $refusal = $this->rules->refusal($key, $english[$key], $text);

        return $refusal === null ? ['ready', (string) __('translations.file.ready')] : self::refused($refusal[0], $refusal[1]);
    }

    /**
     * @param  array<string, string>  $with
     * @return array{0: 'refused', 1: string}
     */
    private static function refused(string $code, array $with = []): array
    {
        return ['refused', (string) __('translations.refusal.'.$code, $with)];
    }

    private static function shield(string $text): string
    {
        return preg_match("/^'*[=+\-@\t\r]/", $text) === 1 ? "'".$text : $text;
    }

    private static function unshield(string $text): string
    {
        return preg_match("/^'+[=+\-@\t\r]/", $text) === 1 ? substr($text, 1) : $text;
    }
}
