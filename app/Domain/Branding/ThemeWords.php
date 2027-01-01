<?php

declare(strict_types=1);

namespace App\Domain\Branding;

/** The name of a field of the look, for a sentence about it. */
final class ThemeWords
{
    public static function field(string $path): string
    {
        $parts = explode('.', $path);
        $language = end($parts);
        $perLanguage = preg_match('/^(login\.welcome|email\.address|email\.legal|copyright)\.[a-z]{2,3}$/', $path) === 1;
        $key = str_replace('.', '_', $perLanguage ? substr($path, 0, -strlen($language) - 1) : (string) preg_replace('/^(senders\.[a-z]+)\..*$/', '$1', $path));
        $name = trans()->has('branding.field.'.$key) ? (string) __('branding.field.'.$key) : (string) __('branding.field.other');

        return $perLanguage ? $name.' · '.__('ref.language_own.'.$language) : $name;
    }

    /** @param list<string> $changes */
    public static function list(array $changes): string
    {
        return implode(', ', array_map(self::field(...), $changes));
    }
}
