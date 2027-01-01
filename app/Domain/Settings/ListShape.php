<?php

declare(strict_types=1);

namespace App\Domain\Settings;

/**
 * The settings that are lists people write themselves (Doc 09 FR-17's quality criteria, Doc 10's
 * review checklist, Doc 14's stop words). The registry can say "a list"; what may stand in it is
 * said here, once, for the page, an import and every other writer.
 */
final class ListShape
{
    private const MOST_CRITERIA = 12;

    private const MOST_LINES = 12;

    private const LONGEST = 160;

    /** @throws ChangeRefused */
    public static function criteria(mixed $value): void
    {
        $list = is_array($value) && array_is_list($value) ? $value : [];
        $fine = $list !== [] && count($list) <= self::MOST_CRITERIA;
        $ids = [];
        foreach ($fine ? $list : [] as $criterion) {
            $criterion = is_array($criterion) ? $criterion : [];
            $id = $criterion['id'] ?? null;
            $weight = $criterion['weight'] ?? null;
            $fine = $fine && is_string($id) && preg_match('/^[a-z0-9_]{1,40}$/', $id) === 1 && ! in_array($id, $ids, true)
                && is_int($weight) && $weight >= 1 && $weight <= 10
                && self::line($criterion['label'] ?? null, self::LONGEST) && count($criterion) === 3;
            $ids[] = $id;
        }
        if (! $fine) {
            throw new ChangeRefused('list_criteria');
        }
    }

    /** @throws ChangeRefused */
    public static function lines(mixed $value): void
    {
        if (! self::perLanguage($value, self::MOST_LINES, self::LONGEST)) {
            throw new ChangeRefused('list_lines');
        }
    }

    /** @throws ChangeRefused */
    public static function words(mixed $value): void
    {
        if (! self::perLanguage($value, 20, 40)) {
            throw new ChangeRefused('list_words');
        }
    }

    /**
     * The list in the reader's language; a language nobody wrote it in reads English, then whatever there is.
     *
     * @return list<string>
     */
    public static function in(mixed $value, string $language): array
    {
        $lists = is_array($value) ? $value : [];
        foreach ([$lists[$language] ?? null, $lists['en'] ?? null, ...array_values($lists)] as $list) {
            if (is_array($list) && $list !== []) {
                return array_values(array_filter($list, 'is_string'));
            }
        }

        return [];
    }

    private static function perLanguage(mixed $value, int $most, int $longest): bool
    {
        if (! is_array($value)) {
            return false;
        }
        foreach ($value as $language => $list) {
            if (! is_string($language) || preg_match('/^[a-z]{2,3}$/', $language) !== 1 || ! is_array($list) || ! array_is_list($list) || count($list) > $most) {
                return false;
            }
            foreach ($list as $line) {
                if (! self::line($line, $longest)) {
                    return false;
                }
            }
        }

        return true;
    }

    private static function line(mixed $line, int $longest): bool
    {
        return is_string($line) && trim($line) !== '' && mb_strlen($line) <= $longest && preg_match('/\p{Cc}/u', $line) === 0;
    }
}
