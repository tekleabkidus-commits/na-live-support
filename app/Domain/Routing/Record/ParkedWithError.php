<?php

declare(strict_types=1);

namespace App\Domain\Routing\Record;

use Illuminate\Support\Facades\DB;

/**
 * Doc 11 FS-04 — "the parked-with-error state is queryable". THE ONE WAY TO ASK: is this ticket
 * parked with an error RIGHT NOW?
 *
 * The state is not a column. It is read from what already exists:
 *   - the ticket's NEWEST routing decision record (routing_decisions, INSERT-only) ended `parked_error`,
 *   - and the ticket is still unassigned and in the open family.
 *
 * So it CLEARS by itself, with no writer to forget, when
 *   - a person takes the ticket or is given it (it has a holder), or
 *   - any later routing run writes a newer record (reopen, unassign, transfer, a rule's assign,
 *     a rescue) — if that run fails again, the newest record is `parked_error` again, or
 *   - the ticket leaves the open family (resolved, closed, spam, merged).
 *
 * A parked ticket STAYS a member of its queue's waiting set (it keeps its place; RoutingPipeline::park() adds one
 * that was in no set at the end), so it is on the queue's screen and in its count. QueueDispatcher asks here and
 * PASSES IT OVER, so availability events do not try it again (only ParkedRetry does, bounded). A pass that
 * rebuilds the waiting set from the database puts such a ticket in like every other open unassigned ticket.
 */
final class ParkedWithError
{
    private const STREAK_WINDOW = 50;

    private const OPEN_FAMILY = ['new', 'open', 'pending_customer', 'pending_internal', 'escalated'];

    public function isParked(string $ticketId): bool
    {
        return $this->among([$ticketId]) !== [];
    }

    /**
     * @param  list<string>  $ticketIds
     * @return list<string> those of the given tickets that are parked with an error now (and, when a queue is named, lie in it)
     */
    public function among(array $ticketIds, ?string $lyingInQueueId = null): array
    {
        if ($ticketIds === []) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($ticketIds), '?'));
        // C-11: "newest" is the database's own clock (`at`), the UUIDv7 id as the tiebreak.
        /** @var list<object{id: string}> $rows */
        $rows = DB::select(
            "SELECT t.id
               FROM tickets t
              WHERE t.id IN ({$marks})
                AND (?::uuid IS NULL OR t.queue_id = ?::uuid)
                AND t.assignee_id IS NULL
                AND t.status IN ('".implode("','", self::OPEN_FAMILY)."')
                AND (SELECT d.outcome FROM routing_decisions d
                      WHERE d.ticket_id = t.id
                      ORDER BY d.at DESC, d.id DESC
                      LIMIT 1) = 'parked_error'
              ORDER BY t.id",
            [...$ticketIds, $lyingInQueueId, $lyingInQueueId],
        );

        return array_map(static fn (object $row): string => $row->id, $rows);
    }

    /**
     * How many times IN A ROW the ticket's newest routing runs ended parked, and when the last one was
     * (database time). A pass that tries a parked ticket again reads this to wait and to stop.
     * The count looks at the newest self::STREAK_WINDOW records only.
     *
     * @return array{times: int, last_at: ?string} times = 0 and last_at = null when the newest record is not a parked one
     */
    public function streak(string $ticketId): array
    {
        /** @var list<object{outcome: string, at: string}> $rows */
        $rows = DB::select(
            'SELECT outcome, at FROM routing_decisions WHERE ticket_id = ? ORDER BY at DESC, id DESC LIMIT '.self::STREAK_WINDOW,
            [$ticketId],
        );
        $times = 0;
        foreach ($rows as $row) {
            if ($row->outcome !== 'parked_error') {
                break;
            }
            $times++;
        }

        return ['times' => $times, 'last_at' => $times > 0 ? $rows[0]->at : null];
    }

    /**
     * The tickets a retry may try now, the longest-parked first: parked with an error now, the newest parked
     * record at least $minutes old (database time, C-11), and fewer than $streakLimit parked runs in a row.
     * The limit on the streak is what bounds the number of records a ticket that always fails can get.
     *
     * @param  ?string  $onlyTicketId  ask for this one ticket only (the re-check under the row lock)
     * @return list<string>
     */
    public function due(int $minutes, int $streakLimit, int $limit, ?string $onlyTicketId = null): array
    {
        /** @var list<object{id: string}> $rows */
        $rows = DB::select(
            "SELECT t.id
               FROM tickets t
               JOIN LATERAL (SELECT d.outcome, d.at FROM routing_decisions d
                              WHERE d.ticket_id = t.id
                              ORDER BY d.at DESC, d.id DESC
                              LIMIT 1) newest ON true
              WHERE t.assignee_id IS NULL
                AND (?::uuid IS NULL OR t.id = ?::uuid)
                AND t.status IN ('".implode("','", self::OPEN_FAMILY)."')
                AND newest.outcome = 'parked_error'
                AND newest.at <= clock_timestamp() - make_interval(mins => ?)
                AND (SELECT count(*) FROM (SELECT d.outcome FROM routing_decisions d
                                            WHERE d.ticket_id = t.id
                                            ORDER BY d.at DESC, d.id DESC
                                            LIMIT ?) run
                      WHERE run.outcome = 'parked_error') < ?
              ORDER BY newest.at ASC, t.id ASC
              LIMIT ?",
            [$onlyTicketId, $onlyTicketId, $minutes, $streakLimit, $streakLimit, $limit],
        );

        return array_map(static fn (object $row): string => $row->id, $rows);
    }

    /**
     * Where the ticket was by its own routing: the queue and department of its newest record that did NOT end parked.
     *
     * @return array{queue_id: ?string, department_id: ?string}|null
     */
    public function ownPlace(string $ticketId): ?array
    {
        /** @var object{queue_id: ?string, department_id: ?string}|null $row */
        $row = DB::table('routing_decisions')->where('ticket_id', $ticketId)->where('outcome', '!=', 'parked_error')
            ->orderByDesc('at')->orderByDesc('id')->first(['queue_id', 'department_id']);

        return $row === null ? null : ['queue_id' => $row->queue_id, 'department_id' => $row->department_id];
    }
}
