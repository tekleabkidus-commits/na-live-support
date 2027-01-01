<?php

declare(strict_types=1);

namespace App\Domain\Reports\Dashboards;

use App\Domain\Reports\Live\FloorScope;
use App\Domain\Reports\Live\FloorStore;
use App\Domain\Reports\Live\FloorView;
use App\Domain\Reports\Query\ReportViewer;

/**
 * B5-D01, FR-12 ("any dashboard, incl. this one"): the live floor as it stands on a wall. The six numbers, the queues and
 * what needs attention are the floor's own, from the same picture the supervisor sees. The list of people is a lock: it is
 * drawn in its place so that nobody takes it for forgotten (US-05). Nothing counted stands on this page (BR-03).
 *
 * Its two own cards, `floor_queues` and `floor_people`, are no widget types: no dashboard can hold them, only this page.
 */
final readonly class WallFloor
{
    private const TILES = ['waiting', 'oldest_wait', 'active_chats', 'agents_online', 'sla_at_risk', 'breaches_today'];

    public function __construct(private FloorStore $floor, private FloorView $view) {}

    /** @return list<BoardWidget> twelve rows: a whole wall */
    public static function widgets(): array
    {
        $out = [];
        foreach (self::TILES as $i => $tile) {
            $out[] = new BoardWidget($tile, $i * 2, 0, 2, 3, ['type' => 'kpi_card', 'metrics' => ['live.'.$tile], 'title' => (string) __('reports_builder.tv.tile.'.$tile)]);
        }
        $out[] = new BoardWidget('queues', 0, 3, 7, 9, ['type' => 'floor_queues']);
        $out[] = new BoardWidget('attention', 7, 3, 5, 7, ['type' => 'activity_feed', 'metrics' => []]);
        $out[] = new BoardWidget('people', 7, 10, 5, 2, ['type' => 'floor_people']);

        return $out;
    }

    /**
     * The two cards that only this page has.
     *
     * @param  list<BoardWidget>  $widgets
     * @return array<string, array<string, mixed>> by widget id
     */
    public function read(array $widgets, ReportViewer $viewer): array
    {
        $out = [];
        foreach ($widgets as $widget) {
            $own = match ($widget->spec['type'] ?? null) {
                'floor_queues' => $this->queues($viewer),
                'floor_people' => ['state' => 'restricted', 'title' => (string) __('reports_builder.tv.people')],
                default => null,
            };
            if ($own !== null) {
                $out[$widget->id] = $own + ['type' => $widget->spec['type'], 'by' => [], 'title' => null, 'options' => (object) []];
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function queues(ReportViewer $viewer): array
    {
        $picture = $this->floor->read()['picture'];
        if (in_array('waiting', $picture['failed'], true)) {
            return ['state' => 'error', 'keys' => ['live.waiting']];
        }
        $rows = [];
        foreach ($this->view->queues($picture, new FloorScope($viewer, $picture)) as $queue) {
            if ($queue['is_active'] || $queue['depth'] > 0) {
                $rows[] = array_intersect_key($queue, ['name' => 1, 'depth' => 1, 'oldest_wait_seconds' => 1, 'eligible' => 1, 'online' => 1]);
            }
        }

        return ['state' => 'live', 'tier' => 'realtime', 'cap_minutes' => $picture['cap_minutes'], 'queues' => $rows];
    }
}
