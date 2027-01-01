<?php

declare(strict_types=1);

namespace App\Domain\Reports\Exports;

/** A customer can call themselves "=HYPERLINK(…)". In a file such a text stays a text: a spreadsheet must not run it. */
final class CellGuard
{
    public static function dangerous(string $text): bool
    {
        return preg_match('/^[\s\x{00A0}\x{FEFF}]*[=+\-@\t\r]/u', $text) === 1;
    }

    /** For CSV, which has no types: the apostrophe is what every spreadsheet reads as "this is a text". */
    public static function csv(string $text): string
    {
        return self::dangerous($text) ? "'".$text : $text;
    }

    /** What XML 1.0 cannot hold is taken out; a broken character would make the whole workbook unreadable. */
    public static function xml(string $text): string
    {
        $clean = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', mb_scrub($text, 'UTF-8'));

        return mb_substr($clean ?? '', 0, 32767); // the most a cell of Excel can hold
    }

    /** A number as a program reads it: "612", "161.5" — never 6.12E+2, never a rounded one. */
    public static function number(int|float $value): string
    {
        if (is_int($value) || (floor($value) === $value && abs($value) < 1e15)) {
            return (string) (int) $value;
        }

        return str_contains((string) $value, 'E') ? rtrim(rtrim(sprintf('%.12F', $value), '0'), '.') : (string) $value;
    }
}
