<?php

declare(strict_types=1);

namespace App\Domain\Routing\Dispatch;

use App\Domain\Routing\Eligibility\RoutableAgents;
use App\Domain\Routing\Pipeline\RoutingPipeline;
use App\Domain\Routing\Record\ParkedWithError;
use App\Domain\Routing\Waiting\WaitingSets;
use App\Models\Ticket;
use Illuminate\Support\Facades\Log;

/**
 * Doc 11 FR-08 step 5 / T-03 / NFR-02 / FS-02 / EC-01 / EC-03 — THE PER-QUEUE DISPATCHER, a
 * pure event reaction: an availability event (agent online, slot freed, membership change)
 * names the queues to run; for each, pop the ZSET HEAD (read-then-commit: head() reads,
 * remove() only after the pipeline reports `assigned`) → the pipeline attempts assignment
 * (optimistic; race → next candidate inside the pipeline) → on `waiting` the ticket stays
 * (and the loop stops: nobody routable); on `assigned` remove and continue with the next
 * head while agents remain; on `parked_error` (FS-04) the ticket STAYS in the set and is passed over from then on, counted as skipped — at most
 * PARKED_IN_A_ROW_LIMIT errors in a row, then stop. No polling loop anywhere (NoPollingLoopTest).
 */
final class QueueDispatcher
{
    /**
     * THE BRAKE (a technical limit of this code, not a rule of a document; ADR 0036 follow-up): after this many
     * routing runs IN A ROW that ended in an engine error, the run stops. A fault that hits every ticket for
     * a moment then parks this many tickets, not the whole queue; the rest stay waiting for the next event.
     */
    public const PARKED_IN_A_ROW_LIMIT = 3;

    /** How far one step looks for a ticket that is not parked: SCAN_PAGES pages of SCAN_PAGE members. Beyond that the queue needs a person. */
    public const SCAN_PAGE = 50;

    public const SCAN_PAGES = 10;

    public function __construct(
        private readonly WaitingSets $waiting,
        private readonly RoutingPipeline $pipeline,
        private readonly RoutableAgents $routable,
        private readonly ParkedRetry $retry,
        private readonly ParkedWithError $parked,
        private readonly int $scanPage = self::SCAN_PAGE,
        private readonly int $scanPages = self::SCAN_PAGES,
    ) {}

    /** @return array{assigned: int, waiting: int, skipped: int} */
    public function run(string $queueId, int $maxAssignments = 100): array
    {
        $assigned = 0;
        $skipped = 0;
        $parkedInARow = 0;
        $passed = 0;
        for ($i = 0; $i < $maxAssignments; $i++) {
            if ($this->routable->forQueue($queueId) === []) {
                break;   // FR-08 step 5: nobody to assign to — the tickets wait for the next event
            }
            // FS-04 "never looping": a ticket parked with an error stays in the set (people see it on the queue's
            // screen, in its place) and is PASSED OVER here. $passed counts the parked members before the next candidate.
            $ticketId = null;
            for ($page = 0; $page < $this->scanPages && $ticketId === null; $page++) {
                $members = $this->waiting->slice($queueId, $passed, $this->scanPage);
                if ($members === []) {
                    break;
                }
                $parkedHere = $this->parked->among($members, $queueId);
                foreach ($members as $member) {
                    if (! in_array($member, $parkedHere, true)) {
                        $ticketId = $member;
                        break;
                    }
                    $passed++;
                }
                if ($ticketId === null && $page === $this->scanPages - 1) {
                    Log::error('routing: the head of a waiting set holds only tickets parked with an error — the queue needs a person', ['queue' => $queueId, 'parked_passed' => $passed]);
                }
            }
            if ($ticketId === null) {
                break;
            }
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
                // FS-04 "never looping": the pipeline has parked it (record saved, THEN put in the set of the queue it
                // lies in). Nothing is removed here; the next step passes it over and goes on with the ticket behind it.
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
