<?php

declare(strict_types=1);

namespace App\Domain\Routing\Supervision;

use App\Domain\Inbox\Status\AgentStatus;
use App\Domain\Org\Membership\EffectiveMembers;
use App\Domain\Routing\Capacity\CapacityResolver;
use App\Domain\Routing\Strategies\LoadBased;
use App\Domain\Routing\Strategies\RoundRobin;
use Illuminate\Support\Facades\DB;

/**
 * Doc 11 §8, FR-09/10/11 (B5-J07, J08, J09, J14) — what a queue will do with its next tickets, in the strategies'
 * own order. A person who is passed over stays in the list with the reason: an order that leaves people out in
 * silence cannot be explained to the person who got nothing all shift.
 *
 * Read only: no pointer moves and nobody is assigned.
 *
 * @phpstan-type Line array{user_id: string, state: 'next'|'full'|'away', load: int, capacity: int}
 */
final class StrategyPreview
{
    private const TICKETS = 4;

    private const LINES = 12;

    public function __construct(
        private readonly EffectiveMembers $members,
        private readonly AgentStatus $status,
        private readonly CapacityResolver $capacity,
        private readonly RoundRobin $roundRobin,
        private readonly LoadBased $loadBased,
    ) {}

    /**
     * @return array{lines: list<Line>, tie: array{count: int, load: int, by: 'idle'|'id'}|null, members: int, online: int, at_capacity: int, free: list<string>}
     */
    public function of(string $queueId, string $strategy): array
    {
        /** @var array<string, Line> $people */
        $people = [];
        $ids = $this->members->eligible($queueId);
        $status = $this->status->currentMany($ids);
        foreach ($ids as $id) {
            $load = $this->capacity->loadFor($id, $queueId);
            $people[$id] = [
                'user_id' => $id,
                'state' => ($status[$id]['status'] ?? null) !== 'online' ? 'away' : ($load['free'] <= 0 ? 'full' : 'next'),
                'load' => $load['load'], 'capacity' => $load['capacity'],
            ];
        }
        ksort($people);
        $routable = array_values(array_map(
            static fn (array $one): array => ['user_id' => $one['user_id'], 'capacity' => $one['capacity'], 'load' => $one['load'], 'free' => $one['capacity'] - $one['load']],
            array_filter($people, static fn (array $one): bool => $one['state'] === 'next'),
        ));
        $online = count(array_filter($people, static fn (array $one): bool => $one['state'] !== 'away'));
        $counts = ['members' => count($people), 'online' => $online, 'at_capacity' => $online - count($routable), 'free' => array_column($routable, 'user_id')];

        if ($strategy === 'round_robin') {
            return ['lines' => $this->ring($queueId, array_values($people)), 'tie' => null] + $counts;
        }
        $order = array_values(array_filter($this->loadBased->order($queueId, $routable, [])['candidates'], 'is_string'));
        $lines = array_map(static fn (string $id): array => $people[$id], $order);
        foreach (['full', 'away'] as $state) {
            $lines = [...$lines, ...array_values(array_filter($people, static fn (array $one): bool => $one['state'] === $state))];
        }

        return ['lines' => array_slice($lines, 0, self::LINES), 'tie' => $this->tie($lines)] + $counts;
    }

    /**
     * The ring from the person after the pointer (FR-09: the pointer is a person, so somebody who is passed over
     * keeps the turn), until four people can take a ticket.
     *
     * @param  list<Line>  $ring  by user id
     * @return list<Line>
     */
    private function ring(string $queueId, array $ring): array
    {
        $pointer = $this->roundRobin->pointer($queueId);
        $after = $pointer === null ? $ring : array_values(array_filter($ring, static fn (array $one): bool => strcmp($one['user_id'], $pointer) > 0));
        $before = $pointer === null ? [] : array_values(array_filter($ring, static fn (array $one): bool => strcmp($one['user_id'], $pointer) <= 0));
        $lines = [];
        $takers = 0;
        foreach ([...$after, ...$before] as $one) {
            if ($takers === self::TICKETS || count($lines) === self::LINES) {
                break;
            }
            $lines[] = $one;
            $takers += $one['state'] === 'next' ? 1 : 0;
        }

        return $lines;
    }

    /**
     * FR-10 in words: how many people share the lowest load, and what decides between them.
     *
     * @param  list<Line>  $lines
     * @return array{count: int, load: int, by: 'idle'|'id'}|null
     */
    private function tie(array $lines): ?array
    {
        $first = $lines[0] ?? null;
        if ($first === null || $first['state'] !== 'next') {
            return null;
        }
        $tied = array_values(array_filter($lines, static fn (array $one): bool => $one['state'] === 'next' && $one['load'] === $first['load']));
        if (count($tied) < 2) {
            return null;
        }
        $last = DB::table('agent_assignment_stats')->whereIn('user_id', array_column($tied, 'user_id'))->pluck('last_assigned_at', 'user_id')->all();

        return ['count' => count($tied), 'load' => $first['load'], 'by' => ($last[$tied[0]['user_id']] ?? null) === ($last[$tied[1]['user_id']] ?? null) ? 'id' : 'idle'];
    }

    /**
     * FR-11: the tickets that wait for a language nobody can take now, by language. Empty when the queue does not
     * match on language. The oldest two hundred waiting tickets are read.
     *
     * @param  list<mixed>  $matchers
     * @param  list<string>  $free  who could take a ticket now
     * @return list<array{language: string, waiting: int}>
     */
    public function missingLanguages(string $queueId, array $matchers, array $free): array
    {
        $byLanguage = array_filter($matchers, static fn (mixed $one): bool => is_array($one) && ($one['attribute'] ?? null) === 'language');
        if ($byLanguage === []) {
            return [];
        }
        /** @var list<object{language: string, waiting: int|string}> $rows */
        $rows = DB::select(
            "SELECT m.language, count(*) AS waiting
               FROM (SELECT conversation_id FROM tickets WHERE queue_id = ? AND assignee_id IS NULL AND status IN ('new', 'open', 'escalated')
                      ORDER BY queued_at LIMIT 200) t
               JOIN LATERAL (SELECT language FROM messages WHERE conversation_id = t.conversation_id AND author_type = 'customer' AND language IS NOT NULL
                              ORDER BY created_at DESC LIMIT 1) m ON true
              WHERE m.language <> '' AND NOT EXISTS (SELECT 1 FROM user_skills s WHERE s.user_id = ANY (?::uuid[]) AND m.language = ANY (s.languages))
              GROUP BY m.language ORDER BY waiting DESC, m.language",
            [$queueId, '{'.implode(',', $free).'}'],
        );

        return array_map(static fn (object $row): array => ['language' => $row->language, 'waiting' => (int) $row->waiting], $rows);
    }
}
