<?php

declare(strict_types=1);

namespace App\Domain\Reports\Dashboards;

use App\Domain\Reports\Query\PanelReader;
use App\Domain\Reports\Registry\MetricRegistry;
use InvalidArgumentException;

/**
 * T-07 at save: the grid's own limits, and the registry's judgement of every widget. The second is asked, never repeated
 * here: what may be built is decided in PanelSpec::faults alone.
 */
final class BoardLayout
{
    public const COLUMNS = 12;

    public const WIDGETS = 24;

    public const ROWS = 200;

    /** type → the smallest width and height on which its content can be read, and the size it starts with */
    public const SIZES = [
        'kpi_card' => ['min' => [2, 2], 'start' => [3, 2]],
        'line' => ['min' => [4, 4], 'start' => [8, 5]],
        'bar' => ['min' => [3, 4], 'start' => [6, 5]],
        'pie' => ['min' => [3, 4], 'start' => [4, 5]],
        'heatmap' => ['min' => [6, 5], 'start' => [8, 6]],
        'table' => ['min' => [4, 4], 'start' => [6, 6]],
        'leaderboard' => ['min' => [3, 4], 'start' => [4, 6]],
        'activity_feed' => ['min' => [3, 4], 'start' => [4, 6]],
    ];

    private const TALLEST = 16;

    public function __construct(private readonly MetricRegistry $registry, private readonly PanelReader $panels) {}

    /**
     * @param  list<BoardWidget>  $widgets
     * @param  list<BoardWidget>  $stored  what the dashboard holds already: a widget that has only grown old since does not
     *                                     stop the save of the others; it stays and says "needs update"
     *
     * @throws BoardRefused
     */
    public function check(array $widgets, array $stored = []): void
    {
        if (count($widgets) > self::WIDGETS) {
            throw new BoardRefused('layout', $this->text('too_many', ['max' => self::WIDGETS]));
        }
        $kept = [];
        foreach ($stored as $widget) {
            $kept[$widget->id] = $this->same($widget);
        }
        $seen = [];
        $faults = [];
        foreach ($widgets as $widget) {
            if (preg_match('/^[a-z0-9-]{1,40}$/', $widget->id) !== 1 || isset($seen[$widget->id])) {
                throw new BoardRefused('layout', $this->text('bad_id'));
            }
            $this->fits($widget);
            foreach ($seen as $other) {
                if ($widget->overlaps($other)) {
                    throw new BoardRefused('layout', $this->text('overlap'));
                }
            }
            $seen[$widget->id] = $widget;
            $wrong = $this->faults($widget);
            if ($wrong !== [] && ($kept[$widget->id] ?? null) !== $this->same($widget)) {
                $faults[$widget->id] = $wrong;
            }
        }
        if ($faults !== []) {
            throw new BoardRefused('widgets', $this->text('widgets', ['count' => count($faults)]), $faults);
        }
    }

    /** @return list<array<string, mixed>> */
    public function faults(BoardWidget $widget): array
    {
        try {
            return $this->panels->explain($widget->panel()->faults($this->registry));
        } catch (InvalidArgumentException $e) {
            return [['code' => 'filter_unknown', 'text' => $e->getMessage()]];
        }
    }

    private function fits(BoardWidget $widget): void
    {
        $type = $widget->spec['type'] ?? null;
        [$narrow, $low] = is_string($type) && isset(self::SIZES[$type]) ? self::SIZES[$type]['min'] : [1, 1];
        if ($widget->x < 0 || $widget->y < 0 || $widget->x + $widget->w > self::COLUMNS || $widget->y + $widget->h > self::ROWS || $widget->w < $narrow || $widget->h < $low || $widget->h > self::TALLEST) {
            throw new BoardRefused('layout', $this->text('out_of_grid'));
        }
    }

    /** What a widget shows, written one way, so that two writings of the same thing are the same. */
    private function same(BoardWidget $widget): string
    {
        try {
            return json_encode($widget->panel()->toArray(), JSON_THROW_ON_ERROR);
        } catch (InvalidArgumentException) {
            return json_encode($widget->spec, JSON_THROW_ON_ERROR);
        }
    }

    /** @param array<string, string|int> $with */
    private function text(string $key, array $with = []): string
    {
        return (string) __('reports_builder.refused.'.$key, $with);
    }
}
