<?php

declare(strict_types=1);

namespace App\Domain\Settings\Transfer;

use Illuminate\Support\Str;

/** The small words all areas share. */
trait Say
{
    /** @return array{verdict: 'ready'|'look'|'blocked', code: ?string, facts: array<string, mixed>} */
    private static function ready(): array
    {
        return ['verdict' => 'ready', 'code' => null, 'facts' => []];
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return array{verdict: 'ready'|'look'|'blocked', code: ?string, facts: array<string, mixed>}
     */
    private static function warn(string $code, array $facts = []): array
    {
        return ['verdict' => 'look', 'code' => $code, 'facts' => $facts];
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return array{verdict: 'ready'|'look'|'blocked', code: ?string, facts: array<string, mixed>}
     */
    private static function blocked(string $code, array $facts = []): array
    {
        return ['verdict' => 'blocked', 'code' => $code, 'facts' => $facts];
    }

    private static function short(string $text): string
    {
        return $text === '' ? (string) __('settings.screen.empty') : Str::limit(str_replace("\n", ' ', $text), 90, '…');
    }

    private static function onOff(bool $on): string
    {
        return (string) __($on ? 'settings.screen.on' : 'settings.screen.off');
    }
}
