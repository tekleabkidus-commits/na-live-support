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
     * @param  bool  $wall  it hangs on a wall: the feed says what happened without whom it happened to
     * @return array<string, mixed>
     */
    public function fill(array $panel, PanelSpec $spec, ReportViewer $viewer, bool $inPerson, bool $wall = false): array
    {
        if ($viewer->scope === 'None') {
            return ['state' => 'no_scope'] + array_diff_key($panel, ['metrics' => 1]);
        }
        try {
            return $spec->type === 'activity_feed' ? $this->feed($panel, $spec, $viewer, $inPerson, $wall) : $this->numbers($panel, $spec, $viewer, $wall);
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
    private function numbers(array $panel, PanelSpec $spec, ReportViewer $viewer, bool $wall): array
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
            $heads[] = $head + self::note($now, count($departments) === 1, $wall) + ['total' => ['value' => $now['value'], 'n' => $now['value'] === null ? 0 : 1, 'of' => is_int($of) ? $of : null, 'per' => null]];
            $panel['as_of'] = $now['as_of'];
            $panel['degraded'] = $now['degraded'];
        }

        return $read === 0 ? ['state' => 'error', 'keys' => $spec->metrics] + $panel : ['metrics' => $heads] + $panel;
    }

    /**
     * The line under a live number, in the words of the live floor's own tile, and whether it is an alarm. An empty queue has
     * no oldest wait: that is good news and is said, not a number that is still missing. A wall has room for a few letters.
     *
     * @param  array{state: string, key: string, value: ?int, more: array<string, mixed>, ...}  $now
     * @return array{note?: string, alarm?: 'warning'|'bad'}
     */
    private static function note(array $now, bool $oneDepartment, bool $wall): array
    {
        if ($now['state'] !== 'live') {
            return [];
        }
        $more = $now['more'];
        $value = $now['value'] ?? 0;
        $short = $wall ? '_short' : '';

        return match ($now['key']) {
            'live.waiting' => ['note' => self::say($wall ? 'tile.waiting_sub_short' : ($oneDepartment ? 'tile.waiting_sub_one' : 'tile.waiting_sub'))],
            'live.oldest_wait' => match (true) {
                $now['value'] === null => ['note' => self::say('tile.nobody_waits')],
                ($more['past_cap'] ?? false) === true => ['note' => self::say('tile.cap'.$short, ['minutes' => Cast::int($more['cap_minutes'] ?? null)]), 'alarm' => 'warning'],
                default => ['note' => self::say('tile.cap_ok', ['minutes' => Cast::int($more['cap_minutes'] ?? null)])],
            },
            'live.active_chats' => ['note' => self::say('tile.active_sub')],
            'live.agents_online' => ['note' => implode(' · ', array_filter([
                Cast::int($more['away'] ?? null) > 0 ? self::say('tile.away', ['count' => Cast::int($more['away'] ?? null)]) : '',
                Cast::int($more['lost'] ?? null) > 0 ? self::say('tile.lost'.$short, ['count' => Cast::int($more['lost'] ?? null)]) : '',
            ])) ?: self::say('tile.all_there')],
            'live.sla_at_risk' => $value === 0
                ? ['note' => self::say('tile.no_risk')]
                : ['note' => implode(', ', array_map(static fn (int|string $stage): string => self::say('stage.'.$stage), array_keys((array) ($more['stages'] ?? [])))), 'alarm' => 'warning'],
            'live.breaches_today' => ['note' => self::say('tile.yesterday'.$short, ['count' => Cast::int($more['yesterday'] ?? null)])] + ($value > 0 ? ['alarm' => 'bad'] : []),
            default => [],
        };
    }

    /** @param array<string, int> $fill */
    private static function say(string $key, array $fill = []): string
    {
        return (string) __('reports_live.'.$key, $fill);
    }

    /**
     * The alerts of the floor. Numbers and names of tickets and people are written for one reader only: the person who
     * looks, with the right to the live floor. A preview as another role and everybody else read "a ticket in Payments"
     * (SEC-05), which is what the feed says to somebody out of scope. A wall reads which queue it was, and never who.
     *
     * @param  array<string, mixed>  $panel
     * @return array<string, mixed>
     */
    private function feed(array $panel, PanelSpec $spec, ReportViewer $viewer, bool $inPerson, bool $wall): array
    {
        $user = User::query()->findOrFail($viewer->userId);
        $own = $inPerson && $this->maps->mapFor($user)->allows('reports.supervisor.live');
        $picture = $this->floor->read()['picture'];
        if (in_array('alerts', $picture['failed'], true)) {
            return ['state' => 'error', 'keys' => []] + $panel;
        }
        $departments = $spec->filters->chosen['department'] ?? [];
        $scope = new FloorScope($own || $wall ? $viewer : new ReportViewer($viewer->userId, 'None', [], [], false, false), $picture, count($departments) === 1 ? $departments[0] : null);
        $lines = [];
        foreach ($this->feed->write($picture['alerts'], $picture, $scope, $user, $wall) as $line) {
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
