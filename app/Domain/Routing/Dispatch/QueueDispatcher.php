<?php

declare(strict_types=1);

namespace App\Domain\Routing\Dispatch;

use App\Domain\Routing\Eligibility\RoutableAgents;
use App\Domain\Routing\Pipeline\RoutingPipeline;
use App\Domain\Routing\Waiting\WaitingSets;
use App\Models\Ticket;

/**
 * Doc 11 FR-08 step 5 / T-03 / NFR-02 / FS-02 / EC-01 / EC-03 — THE PER-QUEUE DISPATCHER, a
 * pure event reaction: an availability event (agent online, slot freed, membership change)
 * names the queues to run; for each, pop the ZSET HEAD (read-then-commit: head() reads,
 * remove() only after the pipeline reports `assigned`) → the pipeline attempts assignment
 * (optimistic; race → next candidate inside the pipeline) → on `waiting` the ticket stays
 * (and the loop stops: nobody routable); on `assigned` remove and continue with the next
 * head while agents remain; on `parked_error` (FS-04) remove, count it as skipped and continue — at most PARKED_IN_A_ROW_LIMIT in a row, then stop. No polling loop anywhere (NoPollingLoopTest).
 */
final class QueueDispatcher
{
    /**
     * THE BRAKE (a technical limit of this code, not a rule of a document; ADR 0036 follow-up): after this many
     * routing runs IN A ROW that ended in an engine error, the run stops. A fault that hits every ticket for
     * a moment then parks this many tickets, not the whole queue; the rest stay waiting for the next event.
     */
    public const PARKED_IN_A_ROW_LIMIT = 3;

    public function __construct(
        private readonly WaitingSets $waiting,
        private readonly RoutingPipeline $pipeline,
        private readonly RoutableAgents $routable,
        private readonly ParkedRetry $retry,
    ) {}

    /** @return array{assigned: int, waiting: int, skipped: int} */
    public function run(string $queueId, int $maxAssignments = 100): array
    {
        $assigned = 0;
        $skipped = 0;
        $parkedInARow = 0;
        for ($i = 0; $i < $maxAssignments; $i++) {
            if ($this->routable->forQueue($queueId) === []) {
                break;   // FR-08 step 5: nobody to assign to — the tickets wait for the next event
            }
            $head = $this->waiting->head($queueId, 1);
            if ($head === []) {
                break;
            }
            $ticketId = $head[0];
            $ticket = Ticket::query()->find($ticketId);
            $placedIn = $ticket instanceof Ticket ? $ticket->getAttribute('queue_id') : null;
            if (! $ticket instanceof Ticket || $ticket->assignee_id !== null || ! is_string($placedIn) || $placedIn !== $queueId
                || ! in_array((string) $ticket->status, ['new', 'open', 'pending_customer', 'pending_internal', 'escalated'], true)) {
                // Stale member (already assigned elsewhere, moved, closed): the mirror drifted — drop it.
                $this->waiting->remove($queueId, $ticketId);
                $skipped++;

                continue;
            }
            $result = $this->pipeline->route($ticket, 'availability', ['explicit_department_id' => is_string($ticket->department_id) ? $ticket->department_id : null, 'explicit_queue_id' => $queueId]);
            if ($result['outcome'] === 'assigned' || $result['outcome'] === 'manual') {
                $this->waiting->remove($queueId, $ticketId);   // FS-02: removal ONLY after the commit
                $assigned++;
                $parkedInARow = 0;

                continue;
            }
            if ($result['outcome'] === 'parked_error') {
                // FS-04 "never looping": a ticket whose routing failed must not stay at the head, or every later
                // event would try the same ticket again and the tickets behind it would never be served. It leaves
                // the waiting set (it stays in its queue, visible to people; ParkedWithError answers for it) and
                // the loop goes on with the next head.
                $this->waiting->remove($queueId, $ticketId);
                $skipped++;
                if (++$parkedInARow >= self::PARKED_IN_A_ROW_LIMIT) {
                    break;   // the brake: the fault is not this one ticket's — leave the rest waiting
                }

                continue;
            }
            break;   // waiting: stop — the next availability event re-runs
        }

        // FS-04 "never lost": after the waiting set, tickets parked by an earlier engine error are tried again (ParkedRetry).
        $this->retry->run($parkedInARow);

        return ['assigned' => $assigned, 'waiting' => $this->waiting->depth($queueId), 'skipped' => $skipped];
    }
}
