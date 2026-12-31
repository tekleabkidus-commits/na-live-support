<?php

declare(strict_types=1);

namespace App\Domain\Reports\Dashboards;

use App\Domain\Reports\Support\Cast;

/**
 * FR-13's tv_config: how a dashboard stands on a wall. A page is a named part of the dashboard's widgets; without pages of
 * its own the widgets are cut into pages that fit the wall, in reading order.
 */
final readonly class TvConfig
{
    public const ROTATION = [10, 15, 20, 30, 60, 120];

    public const REFRESH = [10, 30, 60, 300];

    public const PAGES = 12;

    /** Rows of the grid that a wall shows at once; more would be too small to read from four metres. */
    public const PAGE_ROWS = 12;

    /** @param list<array{name: string, widgets: list<string>}> $pages */
    private function __construct(
        public int $rotation,
        public int $refresh,
        public bool $contrast,
        public bool $still,
        public string $theme,
        public array $pages,
    ) {}

    /** @param array<string, mixed> $kept */
    public static function from(array $kept): self
    {
        $pages = [];
        foreach (is_array($kept['pages'] ?? null) ? $kept['pages'] : [] as $page) {
            $page = Cast::map($page);
            $pages[] = ['name' => mb_substr(trim(Cast::str($page['name'] ?? null) ?? ''), 0, 60), 'widgets' => array_values(array_unique(Cast::strings($page['widgets'] ?? [])))];
        }
        $rotation = Cast::int($kept['rotation_seconds'] ?? null);
        $refresh = Cast::int($kept['refresh_seconds'] ?? null);

        return new self(
            in_array($rotation, self::ROTATION, true) ? $rotation : 20,
            in_array($refresh, self::REFRESH, true) ? $refresh : 30,
            ($kept['high_contrast'] ?? null) === true,
            ($kept['reduce_motion'] ?? null) === true,
            ($kept['theme'] ?? null) === 'light' ? 'light' : 'dark', // a bright wall tires a night shift (B5-S03 §A)
            array_slice($pages, 0, self::PAGES),
        );
    }

    /**
     * The pages as the wall turns them: a page keeps those of its widgets that still exist, and one without any is left out.
     *
     * @param  list<BoardWidget>  $widgets
     * @return list<array{name: string, widgets: list<BoardWidget>}>
     */
    public function turn(array $widgets, string $name): array
    {
        $byId = [];
        foreach ($widgets as $widget) {
            $byId[$widget->id] = $widget;
        }
        $out = [];
        foreach ($this->pages as $page) {
            $these = array_values(array_intersect_key($byId, array_flip($page['widgets'])));
            if ($these !== []) {
                $out[] = ['name' => $page['name'] === '' ? $name : $page['name'], 'widgets' => $these];
            }
        }

        return $out !== [] ? $out : self::cut($widgets, $name);
    }

    /**
     * @param  list<BoardWidget>  $widgets
     * @return list<array{name: string, widgets: list<BoardWidget>}>
     */
    private static function cut(array $widgets, string $name): array
    {
        usort($widgets, static fn (BoardWidget $a, BoardWidget $b): int => [$a->y, $a->x] <=> [$b->y, $b->x]);
        $pages = [];
        $page = [];
        $top = 0;
        foreach ($widgets as $widget) {
            if ($page !== [] && $widget->y + $widget->h - $top > self::PAGE_ROWS) {
                $pages[] = ['name' => $name, 'widgets' => $page];
                $page = [];
            }
            if ($page === []) {
                $top = $widget->y;
            }
            $page[] = $widget;
        }
        if ($page !== []) {
            $pages[] = ['name' => $name, 'widgets' => $page];
        }

        return $pages;
    }

    /** @return array{rotation_seconds: int, refresh_seconds: int, high_contrast: bool, reduce_motion: bool, theme: string, pages: list<array{name: string, widgets: list<string>}>} */
    public function toArray(): array
    {
        return ['rotation_seconds' => $this->rotation, 'refresh_seconds' => $this->refresh, 'high_contrast' => $this->contrast, 'reduce_motion' => $this->still, 'theme' => $this->theme, 'pages' => $this->pages];
    }
}
