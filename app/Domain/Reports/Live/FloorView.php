<?php

declare(strict_types=1);

namespace App\Domain\Reports\Live;

use App\Domain\Reports\Query\ReportViewer;
use App\Domain\Reports\Store\ReportClock;
use App\Models\User;
use DateTimeImmutable;
use DateTimeZone;

/**
 * The floor as ONE person may see it (FR-10): the shared picture, cut to their scope, with the names they know.
 *
 * People: name, status and load are what a supervisor runs the floor with, so they stay for everybody in scope (B5-B07 as
 * drawn). What a person achieved today (handled, resolved, rating) needs `reports.agents.individual` (BR-04): without it
 * these fields are not in the answer at all, and `people` says why.
 *
 * @phpstan-import-type Picture from FloorTruth
 * @phpstan-import-type Floor from FloorStore
 */
final class FloorView
{
    /** Which part of the picture each tile hangs on; a part that failed takes only its own tiles down (B5-B17). */
    private const TILES = ['waiting' => 'waiting', 'oldest_wait' => 'waiting', 'active_chats' => 'active', 'agents_online' => 'agents', 'sla_at_risk' => 'risk', 'breaches_today' => 'breaches'];

    public function __construct(private readonly FloorStore $store, private readonly AlertFeed $feed, private readonly ReportClock $clock) {}

    /** @return array<string, mixed> */
    public function for(User $user, ?string $department = null): array
    {
        $floor = $this->store->read();
        $picture = $floor['picture'];
        $viewer = ReportViewer::of($user);
        $all = new FloorScope($viewer, $picture);
        $language = app()->getLocale();

        $departments = [];
        $without = [];
        foreach ($picture['departments'] as $row) {
            if (! $all->reaches($row['id'])) {
                continue;
            }
            $entry = ['id' => $row['id'], 'name' => self::word($row['name'], $language)];
            $departments[] = $entry;
            if ($row['queues'] === 0 && ($department === null || $department === $row['id'])) {
                $without[] = $entry;
            }
        }
        $department = $department !== null && in_array($department, array_column($departments, 'id'), true) ? $department : null;
        $scope = $department === null ? $all : new FloorScope($viewer, $picture, $department);

        return [
            'version' => $floor['version'], 'behind' => $floor['behind'], 'degraded' => $floor['degraded'],
            'as_of' => $this->iso($picture['read_us']), 'age_ms' => max(0, intdiv($this->clock->nowUs() - $picture['read_us'], 1000)),
            'scope' => $viewer->scope, 'people' => $viewer->seesPeople, 'department' => $department, 'departments' => $departments, 'no_queues' => $without,
            'tiles' => $this->tiles($picture, $scope),
            'queues' => $this->queues($picture, $scope, array_column($departments, 'name', 'id')),
            'agents' => $this->agents($picture, $scope, $viewer),
            'alerts' => in_array('alerts', $picture['failed'], true) ? null : $this->feed->write($picture['alerts'], $picture, $scope, $user),
            'failed' => $picture['failed'],
        ];
    }

    /**
     * The numbers of the strip, and of `live.*` wherever else they stand (LiveNumbers).
     *
     * @param  Picture  $picture
     * @return array<string, array<string, mixed>>
     */
    public function tiles(array $picture, FloorScope $scope): array
    {
        $waiting = 0;
        $oldest = null;
        foreach ($picture['queues'] as $queue) {
            if ($scope->seesQueue($queue)) {
                $waiting += $queue['depth'];
                $oldest = $queue['oldest_us'] === null ? $oldest : min($oldest ?? $queue['oldest_us'], $queue['oldest_us']);
            }
        }
        $active = 0;
        foreach ($picture['active'] as $work) {
            $active += $scope->seesWork($work['department'], $work['queue'], $work['agent']) ? $work['count'] : 0;
        }
        $risk = 0;
        $stages = [];
        foreach ($picture['risk'] as $work) {
            if ($scope->seesWork($work['department'], $work['queue'], $work['agent'])) {
                $risk += $work['count'];
                $stages[$work['stage']] = ($stages[$work['stage']] ?? 0) + $work['count'];
            }
        }
        arsort($stages);
        $today = $yesterday = 0;
        foreach ($picture['breaches'] as $work) {
            if ($scope->seesWork($work['department'], $work['queue'], $work['agent'])) {
                $today += $work['today'];
                $yesterday += $work['yesterday'];
            }
        }
        $people = ['online' => 0, 'away' => 0, 'offline' => 0, 'lost' => 0];
        foreach ($picture['agents'] as $agent) {
            if ($scope->seesAgent($agent)) {
                $people[$agent['reason'] === 'heartbeat_lost' && $agent['status'] === 'away' ? 'lost' : (isset($people[$agent['status']]) ? $agent['status'] : 'offline')]++;
            }
        }
        $wait = $oldest === null ? null : max(0, intdiv($picture['read_us'] - $oldest, 1_000_000));

        $tiles = [
            'waiting' => ['value' => $waiting],
            'oldest_wait' => ['value' => $wait, 'cap_minutes' => $picture['cap_minutes'], 'past_cap' => $wait !== null && $wait >= $picture['cap_minutes'] * 60],
            'active_chats' => ['value' => $active],
            'agents_online' => ['value' => $people['online'], 'of' => array_sum($people), 'away' => $people['away'], 'lost' => $people['lost']],
            'sla_at_risk' => ['value' => $risk, 'stages' => (object) $stages],
            'breaches_today' => ['value' => $today, 'yesterday' => $yesterday],
        ];
        foreach (self::TILES as $tile => $part) {
            $tiles[$tile] = ['key' => 'live.'.$tile] + (in_array($part, $picture['failed'], true) ? ['state' => 'error'] : ['state' => 'ok'] + $tiles[$tile]);
        }

        return $tiles;
    }

    /**
     * The row of Doc 11 §8 (its contract keys, by the same names) with what the drawing adds to it.
     *
     * @param  Picture  $picture
     * @param  array<string, string>  $departments
     * @return list<array<string, mixed>>
     */
    public function queues(array $picture, FloorScope $scope, array $departments = []): array
    {
        $names = array_column($picture['agents'], 'name', 'id');
        $out = [];
        foreach ($picture['queues'] as $queue) {
            if (! $scope->seesQueue($queue)) {
                continue;
            }
            $temporary = [];
            foreach ($queue['members'] as $member) {
                if ($member['until_us'] !== null) {
                    $temporary[] = ['user_id' => $member['id'], 'name' => $names[$member['id']] ?? '', 'until' => $this->iso($member['until_us'])];
                }
            }
            usort($temporary, static fn (array $a, array $b): int => $a['until'] <=> $b['until']);
            $row = [
                'queue_id' => $queue['id'], 'name' => $queue['name'], 'department_id' => $queue['department'], 'department' => $departments[$queue['department']] ?? '',
                'strategy' => $queue['strategy'], 'is_rg' => $queue['is_rg'], 'is_active' => $queue['is_active'],
                'depth' => $queue['depth'], 'oldest_wait_seconds' => $queue['oldest_us'] === null ? null : max(0, intdiv($picture['read_us'] - $queue['oldest_us'], 1_000_000)),
                'starved' => $queue['starved'], 'eligible' => $queue['eligible'], 'online' => $queue['online'], 'members' => count($queue['members']),
                'throughput_30m' => in_array('throughput', $picture['failed'], true) ? null : array_sum(array_slice($queue['spark'], intdiv(FloorTruth::SPARK_STEPS, 2))),
                'spark' => $queue['spark'], 'temporary' => $temporary,
                'no_match' => $queue['no_match'] === null ? null : ['language' => $queue['no_match']['language'], 'name' => self::language($queue['no_match']['language'])],
            ];
            $out[] = $row;
        }
        // the longest wait first, as drawn; an empty queue goes last and keeps the order of the organisation page
        usort($out, static fn (array $a, array $b): int => ($b['oldest_wait_seconds'] ?? -1) <=> ($a['oldest_wait_seconds'] ?? -1));

        return $out;
    }

    /**
     * @param  Picture  $picture
     * @return list<array<string, mixed>>
     */
    private function agents(array $picture, FloorScope $scope, ReportViewer $viewer): array
    {
        $names = array_column($picture['agents'], 'name', 'id');
        $queues = [];
        foreach ($picture['queues'] as $queue) {
            foreach ($scope->hidesQueue($queue['id']) ? [] : $queue['members'] as $member) {
                $queues[$member['id']][] = ['queue_id' => $queue['id'], 'name' => $queue['name'], 'until' => $member['until_us'] === null ? null : $this->iso($member['until_us'])];
            }
        }
        $out = [];
        foreach ($picture['agents'] as $agent) {
            if (! $scope->seesAgent($agent)) {
                continue;
            }
            $lost = $agent['status'] === 'away' && $agent['reason'] === 'heartbeat_lost';
            $row = [
                'id' => $agent['id'], 'name' => $agent['name'], 'status' => $agent['status'],
                // Doc 07 FR-28: the same status means different things by who set it
                'origin' => match (true) {
                    $lost => 'lost', $agent['reason'] === 'forced' => 'forced', $agent['reason'] === 'auto_idle' => 'idle', default => 'self'
                },
                'set_by' => $agent['reason'] === 'forced' && $agent['set_by'] !== null ? ($names[$agent['set_by']] ?? $this->nameOf($agent['set_by'])) : null,
                'since' => $agent['since_us'] === null ? null : $this->iso($agent['since_us']),
                'load' => $agent['load'], 'capacity' => $agent['capacity'], 'own_capacity' => $agent['own_capacity'], 'flagged' => $agent['flagged'],
                'languages' => array_values(array_filter(array_map(self::language(...), $agent['languages']))), 'queues' => $queues[$agent['id']] ?? [],
            ];
            if ($viewer->mayName($agent['id']) && ! in_array('today', $picture['failed'], true)) {
                $row['today'] = ['handled' => $agent['handled'], 'resolved' => $agent['resolved'], 'csat' => $agent['csat'], 'csat_n' => $agent['csat_n']];
            }
            $out[] = $row;
        }
        // who needs a look comes first: lost with work in hand, then online by load, away, offline
        $rank = static fn (array $row): int => match (true) {
            $row['origin'] === 'lost' && $row['load'] > 0 => 0, $row['status'] === 'online' => 1, $row['status'] === 'away' => 2, default => 3
        };
        usort($out, static fn (array $a, array $b): int => $rank($a) <=> $rank($b) ?: $b['load'] <=> $a['load'] ?: strcmp($a['name'], $b['name']));

        return $out;
    }

    public function iso(int $us): string
    {
        return (new DateTimeImmutable('@'.intdiv($us, 1_000_000)))->setTimezone(new DateTimeZone($this->clock->timezone()))->format(DATE_ATOM);
    }

    /** @param array<string, string> $names */
    public static function word(array $names, string $language): string
    {
        return ($names[$language] ?? '') !== '' ? $names[$language] : ($names['en'] ?? (array_values($names)[0] ?? ''));
    }

    public static function language(?string $code): ?string
    {
        if ($code === null || $code === '') {
            return null;
        }
        $name = __('ref.language.'.$code);

        return is_string($name) && $name !== 'ref.language.'.$code ? $name : $code;
    }

    /** A supervisor who is not on the floor themselves. */
    private function nameOf(string $userId): ?string
    {
        $name = User::query()->whereKey($userId)->value('name');

        return is_string($name) ? $name : null;
    }
}
