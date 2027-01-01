<?php

declare(strict_types=1);

namespace App\Domain\Reports\Dashboards;

use App\Domain\Reports\Support\Cast;

/**
 * Ready-made boards to begin with (B5-H16; SS-04's monthly review needs two). A starter is a proposal on the canvas:
 * nothing is stored before the person saves it.
 */
final class BoardStarters
{
    /** @var array<string, array{ask: array<string, string>, widgets: list<array{0: int, 1: int, 2: int, 3: int, 4: array<string, mixed>}>}> x, y, w, h, spec */
    private const ALL = [
        'live_floor' => [
            'ask' => ['preset' => 'today'],
            'widgets' => [
                [0, 0, 2, 2, ['type' => 'kpi_card', 'metrics' => ['live.waiting']]],
                [2, 0, 2, 2, ['type' => 'kpi_card', 'metrics' => ['live.oldest_wait']]],
                [4, 0, 2, 2, ['type' => 'kpi_card', 'metrics' => ['live.active_chats']]],
                [6, 0, 2, 2, ['type' => 'kpi_card', 'metrics' => ['live.agents_online']]],
                [8, 0, 2, 2, ['type' => 'kpi_card', 'metrics' => ['live.sla_at_risk']]],
                [10, 0, 2, 2, ['type' => 'kpi_card', 'metrics' => ['live.breaches_today']]],
                [0, 2, 8, 6, ['type' => 'line', 'metrics' => ['queue.volume_in', 'queue.volume_out']]],
                [8, 2, 4, 6, ['type' => 'activity_feed']],
            ],
        ],
        'service_review' => [
            'ask' => ['preset' => 'last_month'],
            'widgets' => [
                [0, 0, 3, 2, ['type' => 'kpi_card', 'metrics' => ['tickets.created'], 'compare' => 'previous']],
                [3, 0, 3, 2, ['type' => 'kpi_card', 'metrics' => ['tickets.closed'], 'compare' => 'previous']],
                [6, 0, 3, 2, ['type' => 'kpi_card', 'metrics' => ['tickets.frt_bh.median'], 'compare' => 'previous']],
                [9, 0, 3, 2, ['type' => 'kpi_card', 'metrics' => ['sla.attainment'], 'compare' => 'previous']],
                [0, 2, 8, 5, ['type' => 'line', 'metrics' => ['queue.volume_in', 'queue.volume_out']]],
                [8, 2, 4, 5, ['type' => 'pie', 'metrics' => ['tickets.created'], 'by' => ['source']]],
                [0, 7, 12, 6, ['type' => 'table', 'metrics' => ['queue.volume_in', 'queue.volume_out', 'tickets.backlog', 'sla.attainment', 'queue.wait.p90'], 'by' => ['queue'], 'compare' => 'previous']],
                [0, 13, 12, 6, ['type' => 'heatmap', 'metrics' => ['queue.volume_in']]],
            ],
        ],
        'customer_review' => [
            'ask' => ['preset' => 'last_month'],
            'widgets' => [
                [0, 0, 3, 2, ['type' => 'kpi_card', 'metrics' => ['csat.avg'], 'compare' => 'previous']],
                [3, 0, 3, 2, ['type' => 'kpi_card', 'metrics' => ['customers.repeat_rate'], 'compare' => 'previous']],
                [6, 0, 3, 2, ['type' => 'kpi_card', 'metrics' => ['kb.deflection_rate'], 'compare' => 'previous']],
                [9, 0, 3, 2, ['type' => 'kpi_card', 'metrics' => ['sms.cost'], 'compare' => 'previous']],
                [0, 2, 12, 4, ['type' => 'kpi_card', 'metrics' => ['ai.resolution_rate', 'csat.ai.avg', 'ai.reopen_rate'], 'compare' => 'previous']],
                [0, 6, 7, 6, ['type' => 'table', 'metrics' => ['customers.intents'], 'by' => ['intent'], 'compare' => 'previous']],
                [7, 6, 5, 6, ['type' => 'bar', 'metrics' => ['csat.distribution'], 'by' => ['score'], 'options' => ['draw' => 'steps']]],
            ],
        ],
    ];

    /** @return list<array{key: string, name: string, text: string}> */
    public static function offer(bool $live): array
    {
        $out = [];
        foreach (array_keys(self::ALL) as $key) {
            if ($key !== 'live_floor' || $live) {
                $out[] = ['key' => $key, 'name' => (string) __('reports_builder.starter.'.$key.'.name'), 'text' => (string) __('reports_builder.starter.'.$key.'.text')];
            }
        }

        return $out;
    }

    /** @return array{name: string, ask: array<string, string>, widgets: list<BoardWidget>}|null */
    public static function get(string $key): ?array
    {
        $starter = self::ALL[$key] ?? null;
        if ($starter === null) {
            return null;
        }
        $widgets = [];
        foreach ($starter['widgets'] as $i => [$x, $y, $w, $h, $spec]) {
            $widgets[] = new BoardWidget('w'.($i + 1), $x, $y, $w, $h, Cast::map($spec));
        }

        return ['name' => (string) __('reports_builder.starter.'.$key.'.name'), 'ask' => $starter['ask'], 'widgets' => $widgets];
    }
}
