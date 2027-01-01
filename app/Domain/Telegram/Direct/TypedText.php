<?php

declare(strict_types=1);

namespace App\Domain\Telegram\Direct;

/** What somebody typed, without the control characters that no screen shows and PostgreSQL cannot store. */
final class TypedText
{
    public static function of(mixed $raw): string
    {
        return is_string($raw) ? (string) preg_replace('/[^\P{Cc}\r\n\t]/u', '', $raw) : '';
    }
}
