<?php

declare(strict_types=1);

namespace App\Domain\Reports\Dashboards;

use App\Domain\Reports\Live\AlertFeed;
use App\Domain\Reports\Live\FloorScope;
use App\Domain\Reports\Live\FloorStore;
use App\Domain\Reports\Live\LiveNumbers;
use App\Domain\Reports\Query\MetricRefused;
use App\Domain\Reports\Query\PanelSpec;
use App\Domain\Reports\Query\ReportViewer;
use App\Domain\Reports\Support\Cast;
use App\Models\User;
use App\Support\Rbac\CapabilityMapProvider;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * BR-03, FR-13: the value of a live widget, taken from the live floor and never from the stored numbers. When the floor
 * cannot be read the widget says so; it does not fall back to an older or a counted number.
 */
final class LiveTier
{
    private const LINES = 20;

    public function __construct(
        private readonly LiveNumbers $numbers,
        private readonly FloorStore $floor,
        private readonly AlertFeed $feed,
        private readonly CapabilityMapProvider $maps,
    ) {}

    /**
     * @param  array<string, mixed>  $panel  PanelReader's answer with the state `live`: the words, no value yet
     * @return array<string, mixed>
     */
    public function fill(array $panel, PanelSpec $spec, ReportViewer $viewer, bool $inPerson): array
    {
        if ($viewer->scope === 'None') {
            return ['state' => 'no_scope'] + array_diff_key($panel, ['metrics' => 1]);
        }
        try {
            return $spec->type === 'activity_feed' ? $this->feed($panel, $spec, $viewer, $inPerson) : $this->numbers($panel, $spec, $viewer);
        } catch (MetricRefused) {
            return ['state' => 'no_scope'] + array_diff_key($panel, ['metrics' => 1]);
        } catch (Throwable $e) {
            Log::error('reports: a live widget could not be read', ['metric' => 'reports.live_widget_failed', 'keys' => $spec->metrics, 'exception' => $e::class, 'error' => $e->getMessage()]);

            return ['state' => 'error', 'keys' => $spec->metrics] + $panel;
        }
    }

    /**
     * @param  array<string, mixed>  $panel
     * @return array<string, mixed>
     */
    private function numbers(array $panel, PanelSpec $spec, ReportViewer $viewer): array
    {
        // The floor can be cut to one department. Any other filter would be ignored, so the widget says it cannot follow it.
        $departments = $spec->filters->chosen['department'] ?? [];
        $other = array_key_first(array_diff_key($spec->filters->chosen, ['department' => 1])) ?? (count($departments) > 1 ? 'department' : null);
        if ($other !== null) {
            return ['state' => 'unavailable', 'dimension' => $other] + array_diff_key($panel, ['metrics' => 1]);
        }
        $heads = [];
        $read = 0;
        foreach (is_array($panel['metrics'] ?? null) ? $panel['metrics'] : [] as $head) {
            $head = Cast::map($head);
            $now = $this->numbers->value(Cast::str($head['key'] ?? null) ?? '', $viewer, $departments[0] ?? null);
            $read += $now['state'] === 'live' ? 1 : 0;
            $of = $now['more']['of'] ?? null;
            $heads[] = $head + ['total' => ['value' => $now['value'], 'n' => $now['value'] === null ? 0 : 1, 'of' => is_int($of) ? $of : null, 'per' => null]];
            $panel['as_of'] = $now['as_of'];
            $panel['degraded'] = $now['degraded'];
        }

        return $read === 0 ? ['state' => 'error', 'keys' => $spec->metrics] + $panel : ['metrics' => $heads] + $panel;
    }

    /**
     * The alerts of the floor. Numbers and names of tickets and people are written for one reader only: the person who
     * looks, with the right to the live floor. A wall, a preview as another role and everybody else read "a ticket in
     * Payments" (SEC-05), which is what the feed says to somebody out of scope.
     *
     * @param  array<string, mixed>  $panel
     * @return array<string, mixed>
     */
    private function feed(array $panel, PanelSpec $spec, ReportViewer $viewer, bool $inPerson): array
    {
        $user = User::query()->findOrFail($viewer->userId);
        $own = $inPerson && $this->maps->mapFor($user)->allows('reports.supervisor.live');
        $picture = $this->floor->read()['picture'];
        if (in_array('alerts', $picture['failed'], true)) {
            return ['state' => 'error', 'keys' => []] + $panel;
        }
        $departments = $spec->filters->chosen['department'] ?? [];
        $scope = new FloorScope($own ? $viewer : new ReportViewer($viewer->userId, 'None', [], [], false, false), $picture, count($departments) === 1 ? $departments[0] : null);
        $lines = [];
        foreach ($this->feed->write($picture['alerts'], $picture, $scope, $user) as $line) {
            $link = Cast::map($line['link'] ?? null);
            $href = $own ? Cast::str($link['href'] ?? null) : null;
            $tone = Cast::str($line['tone'] ?? null);
            $lines[] = [
                'id' => Cast::str($line['id'] ?? null) ?? '', 'at' => Cast::str($line['at'] ?? null) ?? '', 'tone' => in_array($tone, ['good', 'warning', 'bad'], true) ? $tone : 'neutral',
                'title' => Cast::str($line['title'] ?? null) ?? '', 'text' => Cast::str($line['text'] ?? null) ?? '', 'href' => $href, 'action' => $href === null ? null : Cast::str($link['label'] ?? null),
            ];
        }

        return ['feed' => array_slice($lines, 0, $spec->options['limit'] ?? self::LINES)] + $panel;
    }
}
