<?php

declare(strict_types=1);

namespace App\Domain\Reports\Exports;

use App\Domain\Reports\Support\Cast;

/**
 * A number as the pages write it (resources/js/Components/Reports/format.ts), for the drawn file. A spreadsheet never uses
 * this: there the whole number goes into the cell.
 */
final class FileNumbers
{
    private const LETTERS = ['en' => ['d', 'h', 'm', 's', ''], 'am' => ['ቀን', 'ሰዓ', 'ደቂ', 'ሰከ', ' ']];

    public static function text(?float $value, string $unit, string $language, ?string $currency = null): string
    {
        if ($value === null) {
            return '—';
        }

        return match ($unit) {
            'seconds' => self::duration($value, $language),
            'percent' => $value === 0.0 || $value === 100.0 ? ((int) $value).'%' : number_format($value > 99.9 && $value < 100 ? 99.9 : $value, 1).'%',
            'money' => ($currency === 'ETB' && $language === 'am' ? 'ብር' : ($currency ?? 'ETB')).' '.number_format($value, 2),
            'score', 'ratio', 'times' => number_format($value, 1),
            default => rtrim(rtrim(number_format($value, 1), '0'), '.'),
        };
    }

    /** "2m 41s", "1h 04m", "3d 4h": the two largest parts. */
    private static function duration(float $seconds, string $language): string
    {
        [$d, $h, $m, $s, $glue] = self::LETTERS[$language] ?? self::LETTERS['en'];
        $sign = $seconds < 0 ? '−' : '';
        $abs = abs($seconds);
        if ($abs < 10 && floor($abs) !== $abs) {
            return $sign.number_format($abs, 1).$glue.$s;
        }
        $whole = (int) floor($abs + 0.5);
        $two = static fn (int $big, string $one, int $small, string $other, bool $pad = true): string => number_format($big).$glue.$one.($small === 0 ? '' : ' '.($pad ? sprintf('%02d', $small) : $small).$glue.$other);

        return $sign.match (true) {
            $whole < 60 => $whole.$glue.$s,
            $whole < 3600 => $two(intdiv($whole, 60), $m, $whole % 60, $s),
            $whole < 86400 => $two(intdiv($whole, 3600), $h, intdiv($whole % 3600, 60), $m),
            default => $two(intdiv($whole, 86400), $d, intdiv($whole % 86400, 3600), $h, false),
        };
    }

    /** "+12.4%", "−3.0 pts", "new" — with the sign, so that it never depends on a colour. */
    public static function delta(mixed $delta, string $points, string $new): ?string
    {
        $delta = Cast::map($delta);
        $value = Cast::number($delta['value'] ?? null);
        if (($delta['kind'] ?? null) === 'new') {
            return $new;
        }
        if ($value === null) {
            return null;
        }
        $sign = $value > 0 ? '+' : ($value < 0 ? '−' : '±');

        return $sign.number_format(abs($value), 1).(($delta['kind'] ?? null) === 'points' ? ' '.$points : '%');
    }
}
