<?php

declare(strict_types=1);

namespace App\Domain\Reports\Support;

/** Reads values out of database rows and decoded JSON, where the type is only known at run time. */
final class Cast
{
    public static function str(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : (is_int($value) || is_float($value) ? (string) $value : null);
    }

    public static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    public static function float(mixed $value): float
    {
        return is_numeric($value) ? (float) $value : 0.0;
    }

    public static function number(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    /** @return array<string, mixed> */
    public static function map(mixed $value): array
    {
        $decoded = is_string($value) ? json_decode($value, true) : $value;
        $out = [];
        foreach (is_array($decoded) ? $decoded : [] as $key => $item) {
            $out[(string) $key] = $item;
        }

        return $out;
    }

    /** @return list<string> */
    public static function strings(mixed $value): array
    {
        $decoded = is_string($value) ? json_decode($value, true) : $value;
        $out = [];
        foreach (is_array($decoded) ? $decoded : [] as $item) {
            if (is_string($item) && $item !== '') {
                $out[] = $item;
            }
        }

        return $out;
    }

    /** @return list<string> the elements of a Postgres text[] or uuid[] as it arrives over the wire */
    public static function pgArray(mixed $value): array
    {
        if (! is_string($value) || strlen($value) <= 2) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn (?string $item): string => stripslashes((string) $item),
            str_getcsv(substr($value, 1, -1), ',', '"', '\\'),
        ), static fn (string $item): bool => $item !== '' && $item !== 'NULL'));
    }

    /** @param list<string> $items */
    public static function toPgArray(array $items): string
    {
        return '{'.implode(',', array_map(
            static fn (string $item): string => '"'.addcslashes($item, '"\\').'"',
            $items,
        )).'}';
    }
}
