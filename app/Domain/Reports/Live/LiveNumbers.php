<?php

declare(strict_types=1);

namespace App\Domain\Reports\Live;

use App\Domain\Reports\Query\MetricRefused;
use App\Domain\Reports\Query\ReportViewer;
use App\Domain\Reports\Registry\MetricRegistry;
use InvalidArgumentException;

/**
 * One `live.*` number of the dictionary for one viewer: what a live card of a dashboard and a wall screen show (FR-13).
 * It is the number of the live floor itself, from the same picture, so the two can never say different things.
 *
 * It never comes with a comparison, a trend or a formula of the stored numbers: the tiers do not blend (BR-03).
 */
final class LiveNumbers
{
    public function __construct(private readonly FloorStore $store, private readonly FloorView $view, private readonly MetricRegistry $registry) {}

    /**
     * `state`: live · error (this part of the floor could not be read). `more` holds what the tile says under its number.
     *
     * @return array{state: string, key: string, value: ?int, unit: string, as_of: string, as_of_us: int, version: int, degraded: bool, more: array<string, mixed>}
     */
    public function value(string $key, ReportViewer $viewer, ?string $department = null): array
    {
        $metric = $this->registry->get($key);
        if (! $metric->live()) {
            throw new InvalidArgumentException(sprintf('"%s" is a stored number; MetricQuery answers it (BR-03)', $key));
        }
        if ($viewer->scope === 'None') {
            throw MetricRefused::scope();
        }
        $floor = $this->store->read();
        $picture = $floor['picture'];
        $scope = new FloorScope($viewer, $picture, $department);
        $tile = $key === 'live.alerts' ? $this->alerts($picture, $scope, $viewer) : $this->view->tiles($picture, $scope)[substr($key, 5)];
        $value = $tile['value'] ?? null;

        return [
            'state' => $tile['state'] === 'ok' ? 'live' : 'error', 'key' => $key, 'value' => is_int($value) ? $value : null, 'unit' => $metric->unit,
            'as_of' => $this->view->iso($picture['read_us']), 'as_of_us' => $picture['read_us'], 'version' => $floor['version'], 'degraded' => $floor['degraded'],
            'more' => array_diff_key($tile, ['key' => 1, 'state' => 1, 'value' => 1]),
        ];
    }

    /**
     * Alerts of the last hour in this person's part; what lies outside their scope is not counted, and what is over neither.
     *
     * @param  array{alerts: list<array<string, mixed>>, failed: list<string>, ...}  $picture
     * @return array<string, mixed>
     */
    private function alerts(array $picture, FloorScope $scope, ReportViewer $viewer): array
    {
        if (in_array('alerts', $picture['failed'], true)) {
            return ['key' => 'live.alerts', 'state' => 'error'];
        }
        $count = 0;
        /** @var array{department: ?string, queue: ?string, rg: bool, data: array<string, mixed>} $alert */
        foreach ($picture['alerts'] as $alert) {
            $over = ($alert['data']['over'] ?? false) === true || ($alert['data']['returned'] ?? false) === true || in_array($alert['data']['status'] ?? null, ['healthy', 'active'], true);
            $mine = $alert['department'] === null || ($scope->reaches($alert['department']) && $scope->chosen($alert['department']));
            $count += ! $over && $mine && ! $scope->hidesQueue($alert['queue']) && (! $alert['rg'] || $viewer->seesRg) ? 1 : 0;
        }

        return ['key' => 'live.alerts', 'state' => 'ok', 'value' => $count];
    }
}
