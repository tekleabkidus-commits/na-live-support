<?php

declare(strict_types=1);

namespace App\Support\Audit;

use Illuminate\Support\Arr;

/** The strings that EmbeddedTimeline and SettingProvenance need on another module's page (Doc 17 FR-07). */
final class HistoryCopy
{
    /** @return array<string, mixed> */
    public static function strings(): array
    {
        /** @var array<string, mixed> $all */
        $all = (array) __('audit');

        return Arr::only($all, ['common', 'actor', 'object', 'history', 'log', 'trace']);
    }
}
