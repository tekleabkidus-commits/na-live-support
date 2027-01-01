<?php

declare(strict_types=1);

namespace App\Domain\Reports\Live;

use App\Domain\Reports\Store\ReportClock;
use App\Domain\Reports\Support\Cast;
use App\Domain\Tickets\Storage\TicketScope;
use App\Models\User;
use App\Support\Rbac\CapabilityMap;
use App\Support\Rbac\CapabilityMapProvider;
use DateTimeImmutable;
use DateTimeZone;

/**
 * The alerts of the floor in the reader's words (FR-10): what happened, to what, since when, and the one place to go to.
 *
 * SEC-05: an alert about something outside the reader's scope stays in the feed, because the floor is one floor, but it
 * says "a ticket in Payments" and nothing else: no number, no name, no link, no time left. The server leaves them out;
 * the screen never gets them.
 *
 * @phpstan-import-type Alert from AlertTruth
 * @phpstan-import-type Picture from FloorTruth
 */
final class AlertFeed
{
    /** What it is about decides its colour; `urgent` is what the screen reader hears first (B5-B09). */
    private const TONES = ['sla_breached' => 'bad', 'heartbeat_lost' => 'bad', 'orphaned' => 'bad', 'channel_unreachable' => 'bad', 'sla_warned' => 'warning', 'starved' => 'warning', 'no_skill_match' => 'warning', 'window_closing' => 'warning', 'window_expired' => 'warning', 'channel_health' => 'warning', 'connection' => 'warning', 'gateway' => 'warning', 'ai_anomaly' => 'ai'];

    /** The most urgent first: it leads the spoken summary "3 new alerts. Most urgent: …". */
    private const URGENCY = ['sla_breached', 'heartbeat_lost', 'channel_unreachable', 'orphaned', 'gateway', 'channel_health', 'connection', 'sla_warned', 'window_closing', 'starved', 'no_skill_match', 'window_expired', 'ai_anomaly'];

    private const PLACES = ['heartbeat_lost' => 'agents', 'channel_unreachable' => 'tickets', 'orphaned' => 'tickets', 'starved' => 'queue', 'no_skill_match' => 'queue'];

    public function __construct(private readonly TicketScope $tickets, private readonly CapabilityMapProvider $maps, private readonly ReportClock $clock) {}

    /**
     * @param  list<array<string, mixed>>  $raw  AlertTruth's rows
     * @param  Picture  $picture
     * @param  bool  $wall  read by whoever walks past (SEC-04): what happened and in which queue, never whose ticket or which person, and nothing to press
     * @return list<array<string, mixed>>
     */
    public function write(array $raw, array $picture, FloorScope $scope, User $user, bool $wall = false): array
    {
        $map = $this->maps->mapFor($user);
        $zone = new DateTimeZone($this->clock->timezone());
        $agents = array_column($picture['agents'], null, 'id');
        $queues = array_column($picture['queues'], 'name', 'id');
        $departments = [];
        foreach ($picture['departments'] as $row) {
            $departments[$row['id']] = FloorView::word($row['name'], app()->getLocale());
        }
        /** @var list<Alert> $rows */
        $rows = array_values(array_filter($raw, static fn (array $alert): bool => self::belongs($alert, $scope)));
        $known = $wall ? [] : $this->ticketsOf($user, $map, array_values(array_unique(array_filter(array_column($rows, 'ticket')))));

        $out = [];
        foreach ($rows as $alert) {
            if ($alert['rg'] && ! $scope->seesRg()) {
                continue; // absent, not hidden (Doc 08 BR-03)
            }
            if ($alert['kind'] === 'ai_anomaly') {
                $own = Cast::map($alert['data']['found'] ?? null)[$scope->seesRg() ? 'whole' : 'without_rg'] ?? null;
                if (! is_array($own)) {
                    continue; // found only in the numbers of the other readers
                }
                $alert['data']['delta'] = $own['delta'] ?? null;
            }
            $data = $alert['data'];
            $kind = $alert['kind'];
            $ticket = $alert['ticket'] === null ? null : ($known[$alert['ticket']] ?? null);
            $agent = $alert['agent'] === null ? null : ($agents[$alert['agent']] ?? null);
            $seen = match (true) {
                $wall => $scope->reaches($alert['department']) || ($alert['department'] === null && $alert['ticket'] === null && $alert['agent'] === null),
                $alert['ticket'] !== null => $ticket !== null && $scope->seesWork($alert['department'], $alert['queue'], $alert['agent']),
                $alert['agent'] !== null => $agent !== null && $scope->seesAgent($agent),
                $alert['department'] !== null => $scope->reaches($alert['department']),
                default => $kind !== 'orphaned' && $kind !== 'channel_unreachable' && $kind !== 'heartbeat_lost' || $scope->reaches(null),
            };
            $rank = array_search($kind, self::URGENCY, true);
            $line = ['id' => $alert['id'], 'kind' => $kind, 'tone' => self::TONES[$kind] ?? 'warning', 'urgency' => is_int($rank) ? $rank : 99, 'at' => $this->iso($alert['at_us'], $zone), 'title' => self::say('alert.'.$kind.'.title'), 'hidden' => ! $seen, 'over' => false, 'link' => null];
            if (! $seen) {
                $where = $alert['department'] === null ? null : ($departments[$alert['department']] ?? null);
                // the id of a standing alert names its queue or its agent
                $out[] = ['id' => 'hidden:'.substr(hash('sha256', $alert['id']), 0, 24)] + $line + ['text' => self::say('alert.hidden.'.(self::PLACES[$kind] ?? 'ticket').($where === null ? '_nowhere' : ''), ['department' => $where ?? ''])];

                continue;
            }
            $fill = ['ticket' => $ticket['label'] ?? '', 'queue' => $queues[$alert['queue'] ?? ''] ?? '', 'agent' => $agent['name'] ?? '', 'department' => $departments[$alert['department'] ?? ''] ?? '', 'count' => Cast::int($data['count'] ?? 0)];
            if ($wall) {
                // The words of the feed, written without the ticket, the person and the name of an account; the id would name them too.
                $fill['ticket'] = $fill['agent'] = '';
                $data = array_diff_key($data, in_array($kind, ['channel_unreachable', 'channel_health', 'connection'], true) ? ['line' => 1] : []);
            }
            $out[] = array_replace($line, match ($kind) {
                'sla_breached' => $this->targetMissed($data, $fill, $alert),
                'sla_warned' => $this->targetClose($data, $fill, $alert),
                'window_closing' => $this->windowClosing($data, $fill, $alert, $map, $zone),
                'window_expired' => $this->windowExpired($data, $fill, $alert),
                'starved' => $this->starved($data, $fill, $alert),
                'no_skill_match' => $this->noSkillMatch($data, $fill, $alert),
                'heartbeat_lost' => $this->agentLost($data, $fill, $alert, $map, $zone),
                'channel_unreachable' => $this->lineUnreachable($data, $fill, $alert, $map),
                'orphaned' => $this->orphaned($data, $fill, $alert),
                'channel_health' => $this->lineHealth($data, $fill, $alert, $map),
                'connection' => $this->connection($data, $fill, $alert, $map),
                'gateway' => $this->gateway($data, $fill, $alert, $map),
                'ai_anomaly' => $this->anomaly($data, $fill, $alert, $map),
                default => ['text' => ''],
            }, $wall ? ['id' => 'wall:'.substr(hash('sha256', $alert['id']), 0, 24), 'link' => null] + $this->plain($kind, $data, $fill) : []);
        }
        if ($wall) { // there is room for a few: what is still open and most urgent comes first, the newest of its kind before the older
            usort($out, static fn (array $a, array $b): int => [$a['over'], $a['urgency']] <=> [$b['over'], $b['urgency']]);
        }

        return $out;
    }

    /**
     * The kinds whose sentence begins with a ticket, a person or an account, said again for a wall; and the one that is too
     * long to be read in passing.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, string|int>  $fill
     * @return array{text?: string}
     */
    private function plain(string $kind, array $data, array $fill): array
    {
        if (! in_array($kind, ['sla_breached', 'sla_warned', 'window_closing', 'window_expired', 'heartbeat_lost', 'channel_unreachable', 'starved'], true)) {
            return [];
        }
        $where = $fill['queue'] !== '' ? $fill['queue'] : $fill['department'];
        $fill = ['where' => $where, 'stage' => self::say('stage.'.(Cast::str($data['stage'] ?? null) ?? 'resolution')), 'channel' => self::channel($data['channel'] ?? null), 'minutes' => Cast::int($data['minutes'] ?? 30)] + $fill;
        $over = ($data['over'] ?? false) === true || ($data['returned'] ?? false) === true;

        return ['text' => self::say('alert.wall.'.($where === '' && in_array($kind, ['sla_breached', 'sla_warned', 'window_closing', 'window_expired'], true) ? 'nowhere' : $kind.($over ? '_over' : '').($fill['count'] === 1 && in_array($kind, ['heartbeat_lost', 'channel_unreachable', 'starved'], true) ? '_one' : '')), $fill)];
    }

    /** @param array<string, mixed> $alert */
    private static function belongs(array $alert, FloorScope $scope): bool
    {
        $department = Cast::str($alert['department'] ?? null);

        // With one department chosen the feed is about that department; what concerns every department stays.
        return ! $scope->hidesQueue(Cast::str($alert['queue'] ?? null)) && ($department === null || $scope->chosen($department));
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string|int>  $fill
     * @param  Alert  $alert
     * @return array<string, mixed>
     */
    private function targetMissed(array $data, array $fill, array $alert): array
    {
        $over = ($data['over'] ?? false) === true;
        $fill['stage'] = self::say('stage.'.(Cast::str($data['stage'] ?? null) ?? 'resolution'));

        return ['over' => $over, 'text' => self::say('alert.sla_breached.'.($over ? 'over' : 'text'), $fill), 'link' => self::toTicket($alert)];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string|int>  $fill
     * @param  Alert  $alert
     * @return array<string, mixed>
     */
    private function targetClose(array $data, array $fill, array $alert): array
    {
        $over = ($data['over'] ?? false) === true;
        $fill['stage'] = self::say('stage.'.(Cast::str($data['stage'] ?? null) ?? 'resolution'));

        return ['over' => $over, 'text' => self::say('alert.sla_warned.'.($over ? 'over' : 'text'), $fill), 'link' => self::toTicket($alert)];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string|int>  $fill
     * @param  Alert  $alert
     * @return array<string, mixed>
     */
    private function windowClosing(array $data, array $fill, array $alert, CapabilityMap $map, DateTimeZone $zone): array
    {
        $fill['channel'] = self::channel($data['channel'] ?? null);

        // the screen counts down by itself: the time left would be old in a minute
        return ['text' => self::say('alert.window_closing.text', $fill), 'until' => isset($data['expires_us']) ? $this->iso(Cast::int($data['expires_us']), $zone) : null, 'link' => self::toTicket($alert)];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string|int>  $fill
     * @param  Alert  $alert
     * @return array<string, mixed>
     */
    private function windowExpired(array $data, array $fill, array $alert): array
    {
        $fill['channel'] = self::channel($data['channel'] ?? null);

        return ['text' => self::say('alert.window_expired.text', $fill), 'link' => self::toTicket($alert)];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string|int>  $fill
     * @param  Alert  $alert
     * @return array<string, mixed>
     */
    private function starved(array $data, array $fill, array $alert): array
    {
        $fill['minutes'] = Cast::int($data['minutes'] ?? 30);

        return ['text' => self::say('alert.starved.'.($fill['count'] === 1 ? 'one' : 'text'), $fill), 'link' => self::toQueue($alert)];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string|int>  $fill
     * @param  Alert  $alert
     * @return array<string, mixed>
     */
    private function noSkillMatch(array $data, array $fill, array $alert): array
    {
        $fill['count'] = Cast::int($data['waiting'] ?? 0);
        $fill['language'] = FloorView::language(Cast::str($data['language'] ?? null)) ?? self::say('any_skill');

        return ['text' => self::say('alert.no_skill_match.'.(($data['holds'] ?? false) === true ? 'holds' : 'text'), $fill), 'link' => self::toQueue($alert)];
    }

    /**
     * B5-C12, B5-C13: with the setting in force, so that nobody has to guess whether the tickets are safe already.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, string|int>  $fill
     * @param  Alert  $alert
     * @return array<string, mixed>
     */
    private function agentLost(array $data, array $fill, array $alert, CapabilityMap $map, DateTimeZone $zone): array
    {
        $returned = ($data['returned'] ?? false) === true;
        $auto = ($data['auto_return'] ?? false) === true;

        return [
            'text' => self::say('alert.heartbeat_lost.'.($returned ? 'returned' : 'text').($fill['count'] === 1 ? '_one' : ''), $fill), 'note' => self::say('alert.auto_return.'.($auto ? ($returned ? 'did' : 'on') : 'off')),
            'since' => isset($data['since_us']) ? $this->iso(Cast::int($data['since_us']), $zone) : null, 'auto_return' => $auto, 'over' => $returned,
            'link' => $returned || ! $map->allows('tickets.view') ? null : ['href' => '/inbox?view=rescue', 'label' => self::say('alert.open.rescue')], 'agent_id' => $alert['agent'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string|int>  $fill
     * @param  Alert  $alert
     * @return array<string, mixed>
     */
    private function lineUnreachable(array $data, array $fill, array $alert, CapabilityMap $map): array
    {
        $fill['channel'] = self::channel($data['channel'] ?? null);
        $fill['line'] = Cast::str($data['line'] ?? null) ?? $fill['channel'];

        return ['text' => self::say('alert.channel_unreachable.text'.($fill['count'] === 1 ? '_one' : ''), $fill), 'note' => self::say('alert.auto_return.unreachable'), 'auto_return' => false, 'link' => self::toLines($map) ?? ['href' => '/inbox?view=rescue', 'label' => self::say('alert.open.rescue')]];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string|int>  $fill
     * @param  Alert  $alert
     * @return array<string, mixed>
     */
    private function orphaned(array $data, array $fill, array $alert): array
    {
        $returned = ($data['returned'] ?? false) === true;

        return ['over' => $returned, 'text' => self::say('alert.orphaned.'.($returned ? 'returned' : 'text').($fill['count'] === 1 ? '_one' : ''), $fill), 'link' => $returned ? null : ['href' => '/inbox?view=rescue', 'label' => self::say('alert.open.place')]];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string|int>  $fill
     * @param  Alert  $alert
     * @return array<string, mixed>
     */
    private function lineHealth(array $data, array $fill, array $alert, CapabilityMap $map): array
    {
        $status = Cast::str($data['status'] ?? null) ?? 'degraded';
        $channel = self::channel($data['channel'] ?? null);
        $fill['line'] = ($name = Cast::str($data['line'] ?? null)) === null ? $channel : $channel.' · '.$name;

        return ['tone' => match ($status) {
            'healthy' => 'good', 'down' => 'bad', default => 'warning'
        }, 'over' => $status === 'healthy', 'text' => self::say('alert.channel_health.'.$status, $fill), 'link' => self::toLines($map)];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string|int>  $fill
     * @param  Alert  $alert
     * @return array<string, mixed>
     */
    private function connection(array $data, array $fill, array $alert, CapabilityMap $map): array
    {
        $status = Cast::str($data['status'] ?? null) ?? 'paused';
        $fill['line'] = Cast::str($data['line'] ?? null) ?? self::say('alert.connection.some');

        return ['tone' => match ($status) {
            'active' => 'good', 'revoked' => 'bad', default => 'warning'
        }, 'over' => $status === 'active', 'text' => self::say('alert.connection.'.$status, $fill), 'link' => self::toLines($map)];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string|int>  $fill
     * @param  Alert  $alert
     * @return array<string, mixed>
     */
    private function gateway(array $data, array $fill, array $alert, CapabilityMap $map): array
    {
        $status = Cast::str($data['status'] ?? null) ?? 'degraded';
        $open = Cast::str($data['circuit'] ?? null) === 'open';
        $fill['line'] = Cast::str($data['line'] ?? null) ?? '';
        $fill['count'] = Cast::int($data['waiting'] ?? 0);
        $key = $status !== 'healthy' && $open ? 'open' : $status;

        return ['tone' => match ($status) {
            'healthy' => 'good', 'down' => 'bad', default => 'warning'
        }, 'over' => $status === 'healthy', 'text' => self::say('alert.gateway.'.$key, $fill), 'link' => $map->allows('sms.gateways.view') ? ['href' => '/admin/sms/gateways', 'label' => self::say('alert.open.gateways')] : null];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string|int>  $fill
     * @param  Alert  $alert
     * @return array<string, mixed>
     */
    private function anomaly(array $data, array $fill, array $alert, CapabilityMap $map): array
    {
        $kind = Cast::str($data['kind'] ?? null) ?? 'volume';
        $delta = isset($data['delta']) ? Cast::int($data['delta']) : null;
        $fill['delta'] = $delta ?? 0;
        $fill['intent'] = str_replace(['_', '.'], ' ', Cast::str($data['intent'] ?? null) ?? '');

        return ['text' => self::say('alert.ai_anomaly.'.$kind.($delta === null && $kind !== 'sentiment' ? '_new' : ''), $fill), 'link' => $map->allows('reports.view') ? ['href' => '/reports/'.($kind === 'intent' ? 'ai' : 'customer').'?preset=today', 'label' => self::say('alert.open.report')] : null];
    }

    /**
     * Number and customer of the tickets this person may open; the others simply are not in the answer.
     *
     * @param  list<string>  $ids
     * @return array<string, array{label: string}>
     */
    private function ticketsOf(User $user, CapabilityMap $map, array $ids): array
    {
        if ($ids === [] || ! $map->allows('tickets.view')) {
            return [];
        }
        $out = [];
        /** @var object{id: string, number: int|string, customer: ?string} $row */
        foreach ($this->tickets->query($user)->whereIn('tickets.id', $ids)->leftJoin('customers as cu', 'cu.id', '=', 'tickets.customer_id')
            ->selectRaw('tickets.id, tickets.number, coalesce(cu.display_name, cu.username) AS customer')->toBase()->get()->all() as $row) {
            $out[$row->id] = ['label' => '#'.$row->number.($row->customer === null ? '' : ' · '.$row->customer)];
        }

        return $out;
    }

    /**
     * @param  Alert  $alert
     * @return array{href: string, label: string}
     */
    private static function toTicket(array $alert): array
    {
        return ['href' => '/inbox/t/'.$alert['ticket'], 'label' => self::say('alert.open.ticket')];
    }

    /**
     * @param  Alert  $alert
     * @return array{queue: ?string, label: string}
     */
    private static function toQueue(array $alert): array
    {
        return ['queue' => $alert['queue'], 'label' => self::say('alert.open.queue')];
    }

    /** @return array{href: string, label: string}|null */
    private static function toLines(CapabilityMap $map): ?array
    {
        return match (true) {
            $map->allows('telegram.health.view') => ['href' => '/admin/telegram/health', 'label' => self::say('alert.open.lines')],
            $map->allows('telegram.connections.manage') => ['href' => '/admin/telegram/connections', 'label' => self::say('alert.open.lines')],
            default => null,
        };
    }

    private static function channel(mixed $channel): string
    {
        $key = Cast::str($channel) ?? '';
        $text = __('reports_live.channel.'.$key);

        return is_string($text) && $text !== 'reports_live.channel.'.$key ? $text : $key;
    }

    /** @param array<string, string|int> $fill */
    private static function say(string $key, array $fill = []): string
    {
        $text = __('reports_live.'.$key, array_map(strval(...), $fill));

        return is_string($text) ? $text : '';
    }

    private function iso(int $us, DateTimeZone $zone): string
    {
        return (new DateTimeImmutable('@'.intdiv($us, 1_000_000)))->setTimezone($zone)->format(DATE_ATOM);
    }
}
