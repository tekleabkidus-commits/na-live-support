<?php

declare(strict_types=1);

namespace App\Support\Audit;

/** The strings that EmbeddedTimeline and SettingProvenance need on another module's page (Doc 17 FR-07). */
final class HistoryCopy
{
    /** @return array<string, mixed> */
    public static function strings(): array
    {
        /** @var array<string, mixed> $all */
        $all = (array) __('audit');

        return array_intersect_key($all, array_flip(['common', 'actor', 'object', 'history', 'log', 'trace']));
    }
}
