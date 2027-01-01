<?php

declare(strict_types=1);

namespace App\Support\Values;

/** A value from a row or a form as the type that the code needs; what is neither text nor a number is nothing. */
final class Scalar
{
    public static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    public static function number(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    /** @return list<string> */
    public static function texts(mixed $values): array
    {
        return is_array($values) ? array_values(array_map(self::text(...), $values)) : [];
    }
}
