<?php

declare(strict_types=1);

namespace App\Domain\Reports\Live;

use App\Domain\Org\Membership\EffectiveMembers;
use App\Domain\Reports\Query\ReportViewer;
use App\Domain\Reports\Sources\EventTime;
use App\Domain\Reports\Store\ReportClock;
use App\Domain\Reports\Support\Cast;
use App\Domain\Routing\Supervision\DragReassign;
use App\Domain\Routing\Supervision\PullInDialog;
use App\Domain\Routing\Supervision\QueueTableRow;
use App\Domain\Routing\Waiting\WaitingSets;
use App\Domain\Tickets\Metrics\MetricExclusion;
use App\Domain\Tickets\Storage\TicketScope;
use App\Models\User;
use App\Support\Rbac\CapabilityMapProvider;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What stands behind a number of the floor, and what a supervisor reads before stepping in (FR-08, FR-11). Reads only:
 * every step itself goes through the door of Doc 07 or Doc 11 that owns it, with its own permission and audit entry.
 *
 * Null always means "not there for you", and the door answers 404 for both reasons (C-10).
 *
 * @phpstan-import-type Picture from FloorTruth
 * @phpstan-import-type Queue from FloorTruth
 */
final class FloorDetails
{
    private const PAGE = 25;

    private const WHOLE_SET = 5_000;

    public function __construct(
        private readonly FloorStore $store,
        private readonly FloorView $view,
        private readonly TicketScope $tickets,
        private readonly MetricExclusion $exclusion,
        private readonly WaitingSets $waiting,
        private readonly CapabilityMapProvider $maps,
        private readonly EffectiveMembers $members,
        private readonly DragReassign $drag,
        private readonly PullInDialog $pullIn,
        private readonly QueueTableRow $row,
        private readonly ReportClock $clock,
    ) {}

    /**
     * The tickets that wait in a queue, in the order in which the router will serve them (B5-B03).
     *
     * @return array<string, mixed>|null
     */
    public function queue(User $user, string $queueId, ?string $cursor): ?array
    {
        [$picture, $queue] = $this->find($user, $queueId);
        if ($queue === null) {
            return null;
        }
        [$score, $after] = $cursor !== null && preg_match('/^(\d+):([0-9a-f-]{36})$/', $cursor, $m) === 1 ? [(int) $m[1], $m[2]] : [null, null];
        $next = null;
        try {
            $places = $this->waiting->cursorPage($queueId, $score, $after, self::PAGE + 1);
            if (count($places) > self::PAGE) {
                array_pop($places);
                $last = $places[count($places) - 1];
                $next = $last['score'].':'.$last['id'];
            }
            $ids = array_column($places, 'id');
            // FS-02: the set is a mirror. A ticket that waits and is missing in it still stands here, after the others.
            $placed = $next === null ? $this->waiting->slice($queueId, 0, self::WHOLE_SET) : null;
        } catch (Throwable $e) {
            report($e); // Redis is away: the longest wait first, one page
            $ids = $placed = null;
        }
        $starvedBefore = $picture['read_us'] - $picture['cap_minutes'] * 60_000_000;
        $rows = $this->waitingRows($user, $queueId, $ids, $starvedBefore);
        if ($placed !== null) {
            $rows = [...$rows, ...$this->waitingRows($user, $queueId, null, $starvedBefore, $placed)];
        }
        // Doc 11's own row says what customers are told to expect; a queue without a clear answer simply says nothing.
        try {
            $contract = $this->row->row($queueId);
            $promise = ['band' => $contract['band'], 'degraded' => $contract['degraded']];
        } catch (Throwable $e) {
            report($e);
            $promise = null;
        }

        return ['queue_id' => $queueId, 'name' => $queue['name'], 'is_rg' => $queue['is_rg'], 'strategy' => $queue['strategy'], 'depth' => $queue['depth'], 'promise' => $promise, 'tickets' => $rows, 'next_cursor' => $next];
    }

    /**
     * The open tickets one person holds: for Monitor, for Rescue, and for moving one of them.
     *
     * @return array<string, mixed>|null
     */
    public function agent(User $user, string $agentId): ?array
    {
        $picture = $this->store->read()['picture'];
        $scope = new FloorScope(ReportViewer::of($user), $picture);
        foreach ($picture['agents'] as $agent) {
            if ($agent['id'] === $agentId && $scope->seesAgent($agent)) {
                $rows = [];
                foreach ($this->rows($user, 't.assignee_id = ?', [$agentId], 't.last_status_changed_at DESC, t.id', 50) as $row) {
                    if (! $scope->hidesQueue(Cast::str($row['queue_id'] ?? null))) {
                        $rows[] = $row;
                    }
                }

                return ['id' => $agentId, 'name' => $agent['name'], 'load' => $agent['load'], 'capacity' => $agent['capacity'], 'tickets' => $rows];
            }
        }

        return null;
    }

    /**
     * B5-C01: the ticket, whom the router would pick (a dry run, nothing moves), and who may be given it at all.
     *
     * @return array<string, mixed>|null
     */
    public function reassign(User $user, string $ticketId): ?array
    {
        $ticket = $this->rows($user, 't.id = ?', [$ticketId], 't.id', 1)[0] ?? null;
        if ($ticket === null) {
            return null;
        }
        $context = $this->drag->context($ticketId);
        $picture = $this->store->read()['picture'];
        $scope = new FloorScope(ReportViewer::of($user), $picture);
        $department = Cast::str($ticket['department_id'] ?? null);
        $may = [];
        foreach ($picture['agents'] as $agent) {
            if (! $scope->seesAgent($agent) || $agent['id'] === $context['current_assignee_id']) {
                continue;
            }
            $person = User::query()->find($agent['id']);
            // The rule of the door itself: the new holder must be able to open the ticket (Doc 06 FR-15).
            if ($person instanceof User && ($department === null || $this->members->reaches($person, $department))) {
                $may[] = $agent['id'];
            }
        }
        $pick = null;
        foreach ($picture['agents'] as $agent) {
            if ($agent['id'] === $context['router_would_pick']) {
                $pick = ['id' => $agent['id'], 'name' => $agent['name'], 'load' => $agent['load'], 'capacity' => $agent['capacity']];
            }
        }

        return $context + ['ticket' => $ticket, 'pick' => $pick, 'may' => $may];
    }

    /**
     * Whether a reassignment can still be taken back (owner ruling in B5-S02: undo is the opposite step through the same
     * doors, never an erasure; where it is not possible any more, the reason is said).
     *
     * @return array{allowed: bool, reason: ?string, action: ?string, to: ?string}|null
     */
    public function undo(User $user, string $ticketId, string $recordId): ?array
    {
        $ticket = $this->rows($user, 't.id = ?', [$ticketId], 't.id', 1)[0] ?? null;
        /** @var object{assigned_to: ?string, record: string, at: string}|null $record */
        $record = DB::table('routing_decisions')->where('id', $recordId)->where('ticket_id', $ticketId)->where('trigger', 'manual')->first(['assigned_to', 'record', 'at']);
        if ($record === null) {
            return null;
        }
        $no = static fn (string $reason): array => ['allowed' => false, 'reason' => $reason, 'action' => null, 'to' => null];
        if ($ticket === null) {
            return $no('gone'); // it left the reader's scope with the move, or it was closed meanwhile
        }
        if (Cast::str($ticket['assignee_id'] ?? null) !== $record->assigned_to) {
            return $no('moved');
        }
        $replied = DB::table('messages')->where('conversation_id', $ticket['conversation_id'])->where('direction', 'out')->where('author_type', 'agent')->where('is_internal', false)
            ->where('author_id', $record->assigned_to)->where('created_at', '>=', $record->at)->exists();
        if ($replied) {
            return $no('replied');
        }
        $before = null;
        foreach (Cast::map(Cast::map($record->record)['steps'] ?? []) as $step) {
            $before ??= Cast::str(Cast::map(Cast::map($step)['input'] ?? [])['old_assignee_id'] ?? null);
        }
        if ($before !== null) {
            return ['allowed' => true, 'reason' => null, 'action' => 'reassign', 'to' => $before];
        }

        return $this->maps->mapFor($user)->allows('tickets.assign') ? ['allowed' => true, 'reason' => null, 'action' => 'unassign', 'to' => null] : $no('right');
    }

    /**
     * B5-C03: Doc 11's dialog contract, with the names it leaves to this page. Whoever is on the floor comes first; a
     * search reaches everybody else.
     *
     * @return array<string, mixed>|null
     */
    public function pullIn(User $user, string $queueId, ?string $search): ?array
    {
        [$picture, $queue] = $this->find($user, $queueId);
        if ($queue === null) {
            return null;
        }
        if ($search !== null && $search !== '') {
            $among = Cast::strings(DB::table('users')->whereNull('disabled_at')->whereNull('service_account_at')->where('name', 'ilike', '%'.addcslashes($search, '%_\\').'%')->orderBy('name')->limit(20)->pluck('id')->all());
        } else {
            $rank = ['online' => 0, 'away' => 1];
            $people = $picture['agents'];
            usort($people, static fn (array $a, array $b): int => ($rank[$a['status']] ?? 2) <=> ($rank[$b['status']] ?? 2) ?: $a['load'] <=> $b['load'] ?: strcmp($a['name'], $b['name']));
            $among = array_column($people, 'id');
        }
        $payload = $this->pullIn->payload($queueId, $queue['depth'], $queue['eligible'], $among);
        $ids = array_column($payload['candidates'], 'user_id');
        $names = DB::table('users')->whereIn('id', $ids)->pluck('name', 'id')->all();
        $homes = [];
        // asked now, not taken from the picture: a visit that ended a second ago must not lock the person in this dialog
        $elsewhere = array_fill_keys(Cast::strings(DB::table('queue_members')->where('kind', 'temporary')->whereNull('ended_at')->whereRaw('expires_at > clock_timestamp()')->whereIn('user_id', $ids)->pluck('user_id')->all()), true);
        $scope = new FloorScope(ReportViewer::of($user), $picture);
        foreach ($picture['queues'] as $other) {
            foreach ($other['members'] as $member) {
                if ($member['until_us'] === null && ! $scope->hidesQueue($other['id'])) {
                    $homes[$member['id']][] = $other['name'];
                }
            }
        }
        $people = [];
        foreach ($ids as $id) {
            // one temporary membership at a time: Doc 11's door would refuse a second one
            $people[$id] = ['name' => Cast::str($names[$id] ?? null) ?? '', 'queues' => $homes[$id] ?? [], 'busy' => isset($elsewhere[$id])];
        }
        $until = new \DateTimeImmutable($payload['default_expires_at']);
        $local = $until->setTimezone(new \DateTimeZone($this->clock->timezone()));

        return ['name' => $queue['name'], 'online' => $queue['online'], 'oldest_wait_seconds' => $queue['oldest_us'] === null ? null : intdiv($picture['read_us'] - $queue['oldest_us'], 1_000_000),
            'people' => (object) $people, 'default_expires_at' => $local->format(DATE_ATOM),
            // the last second of the day is what Doc 11 answers when no closing time is ahead
            'default_is_shift_end' => $local->format('H:i:s') !== '23:59:59'] + $payload;
    }

    /**
     * B5-C07: exactly the people the broadcast will name, counted by the same rule as the door that sends it.
     *
     * @return array{queue_id: string, name: string, count: int, online: int, away: int, offline: int, temporary: int}|null
     */
    public function recipients(User $user, string $queueId): ?array
    {
        [$picture, $queue] = $this->find($user, $queueId);
        if ($queue === null) {
            return null;
        }
        $status = array_column($picture['agents'], 'status', 'id');
        $people = [];
        $temporary = 0;
        foreach ($this->members->members($queueId) as $member) {
            $people[$member['user_id']] = $status[$member['user_id']] ?? 'offline';
            $temporary += $member['via'] === 'temporary' ? 1 : 0;
        }
        $by = array_count_values($people);

        return ['queue_id' => $queueId, 'name' => $queue['name'], 'count' => count($people), 'online' => $by['online'] ?? 0, 'away' => $by['away'] ?? 0, 'offline' => $by['offline'] ?? 0, 'temporary' => $temporary];
    }

    /** @return array{0: Picture, 1: Queue|null} */
    private function find(User $user, string $queueId): array
    {
        $picture = $this->store->read()['picture'];
        $scope = new FloorScope(ReportViewer::of($user), $picture);
        foreach ($picture['queues'] as $queue) {
            if ($queue['id'] === $queueId && $scope->seesQueue($queue)) {
                return [$picture, $queue];
            }
        }

        return [$picture, null];
    }

    /**
     * @param  list<string>|null  $order  the ids of this page in the router's order; null = read by age
     * @param  list<string>  $known  left out when read by age: they have a place already
     * @return list<array<string, mixed>>
     */
    private function waitingRows(User $user, string $queueId, ?array $order, int $starvedBeforeUs, array $known = []): array
    {
        $where = 't.queue_id = ? AND t.assignee_id IS NULL';
        $rows = $order === null
            ? $this->rows($user, $where.' AND t.id <> ALL(?::uuid[])', [$queueId, Cast::toPgArray($known)], 'coalesce(t.queued_at, t.created_at), t.id', self::PAGE)
            : $this->rows($user, $where.' AND t.id = ANY(?::uuid[])', [$queueId, Cast::toPgArray($order)], 't.id', self::PAGE);
        if ($order !== null) {
            $place = array_flip($order);
            usort($rows, static fn (array $a, array $b): int => $place[Cast::str($a['id']) ?? ''] <=> $place[Cast::str($b['id']) ?? '']);
        }

        return array_map(static fn (array $row): array => $row + ['starved' => Cast::int($row['since_us']) <= $starvedBeforeUs], $rows);
    }

    /**
     * Open tickets this person may see; spam and test chats never (BR-02).
     *
     * @param  literal-string  $where
     * @param  list<string>  $bindings
     * @param  literal-string  $order
     * @return list<array<string, mixed>>
     */
    private function rows(User $user, string $where, array $bindings, string $order, int $limit): array
    {
        if (! $this->maps->mapFor($user)->allows('tickets.view')) {
            return [];
        }
        $mine = $this->tickets->query($user)->select('tickets.id')->toBase();
        $out = [];
        /** @var object{id: string, number: int|string, conversation_id: string, subject: ?string, status: string, priority: string, customer: ?string, channel: ?string, since_us: int|string, assignee_id: ?string, department_id: ?string, queue_id: ?string, queue: ?string, record_id: ?string} $row */
        foreach (DB::select('SELECT t.id, t.number, t.conversation_id, t.subject, t.status, t.priority, coalesce(cu.display_name, cu.username) AS customer, c.channel, '.EventTime::us('coalesce(t.queued_at, t.created_at)').' AS since_us,
                    t.assignee_id, coalesce(t.department_id, q.department_id) AS department_id, t.queue_id, q.name AS queue,
                    (SELECT r.id FROM routing_decisions r WHERE r.ticket_id = t.id ORDER BY r.at DESC, r.id DESC LIMIT 1) AS record_id
               FROM tickets t LEFT JOIN customers cu ON cu.id = t.customer_id LEFT JOIN conversations c ON c.id = t.conversation_id LEFT JOIN queues q ON q.id = t.queue_id
              WHERE '.$where.' AND '.FloorTruth::openSql().' AND '.$this->exclusion->includedSql('t.status', 't.conversation_id').' AND t.id IN ('.$mine->toSql().') ORDER BY '.$order.' LIMIT '.$limit, [...$bindings, ...$mine->getBindings()]) as $row) {
            $channel = __('reports_live.channel.'.$row->channel);
            $out[] = [
                'id' => $row->id, 'number' => (int) $row->number, 'conversation_id' => $row->conversation_id, 'subject' => $row->subject, 'status' => $row->status, 'priority' => $row->priority, 'customer' => $row->customer,
                'channel' => is_string($channel) && ! str_starts_with($channel, 'reports_live.') ? $channel : $row->channel, 'since_us' => (int) $row->since_us, 'since' => $this->view->iso((int) $row->since_us),
                'assignee_id' => $row->assignee_id, 'department_id' => $row->department_id, 'queue_id' => $row->queue_id, 'queue' => $row->queue, 'record_id' => $row->record_id,
            ];
        }

        return $out;
    }
}
