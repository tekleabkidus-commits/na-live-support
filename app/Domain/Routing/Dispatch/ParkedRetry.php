<?php

declare(strict_types=1);

namespace App\Domain\Routing\Dispatch;

use App\Domain\Routing\Pipeline\RoutingPipeline;
use App\Domain\Routing\Record\ParkedWithError;
use App\Domain\Routing\Waiting\WaitingSets;
use App\Models\Ticket;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Doc 11 FS-04 ("never lost") + FR-08 step 5 ("re-evaluated on every availability event") — a ticket
 * parked after an engine error is TRIED AGAIN, on an availability event, through the normal pipeline.
 *
 * No schedule and no loop of its own (NFR-02): QueueDispatcher calls this once at the end of an
 * availability run. It looks at the whole company, not only at the run's queue: a retry first puts
 * the ticket back in its own place (its queue's waiting set); the agent comes after, on that queue's
 * own event. So a ticket that a fault moved into a default queue with no members is tried too.
 *
 * The three numbers are technical limits of this code, not rules of a document (ADR 0036 follow-up).
 * The limit: no availability event, no retry — the ticket stays visible in Unassigned.
 */
final class ParkedRetry
{
    /** A parked ticket is tried again when its newest parked record is at least this old (database time). */
    public const WAIT_MINUTES = 10;

    /** A ticket with this many parked runs in a row is left for a person: the first failure plus three retries. */
    public const STREAK_LIMIT = 4;

    /** At most this many parked tickets are tried in one availability run, the longest-parked first. */
    public const PER_RUN = 3;

    public function __construct(
        private readonly ParkedWithError $parked,
        private readonly RoutingPipeline $pipeline,
        private readonly WaitingSets $waiting,
        private readonly int $waitMinutes = self::WAIT_MINUTES,
    ) {}

    /**
     * @param  int  $errorsInARow  the dispatcher's brake counter so far in this run
     * @return array{tried: int, errors_in_a_row: int}
     */
    public function run(int $errorsInARow = 0): array
    {
        $tried = 0;
        foreach ($this->parked->due($this->waitMinutes, self::STREAK_LIMIT, self::PER_RUN) as $ticketId) {
            if ($errorsInARow >= QueueDispatcher::PARKED_IN_A_ROW_LIMIT) {
                break;   // the brake counts the waiting set and the retries together
            }
            try {
                $outcome = $this->retryOne($ticketId);
            } catch (Throwable $e) {
                // Even the parking could not be saved (the store itself is down). One ticket must never end the run for
                // the others: it stays parked as it was, it is logged, and it counts for the brake.
                Log::error('routing: the retry of a parked ticket failed and could not be recorded', ['ticket_id' => $ticketId, 'error' => $e->getMessage()]);
                $tried++;
                $errorsInARow++;

                continue;
            }
            if ($outcome === null) {
                continue;
            }
            $tried++;
            $errorsInARow = $outcome === 'parked_error' ? $errorsInARow + 1 : 0;
        }

        return ['tried' => $tried, 'errors_in_a_row' => $errorsInARow];
    }

    /** One parked ticket under its row lock. null = not tried (somebody else has it, or it is no longer due). */
    private function retryOne(string $ticketId): ?string
    {
        return DB::transaction(function () use ($ticketId): ?string {
            // SKIP LOCKED: two dispatchers never wait for each other and never take the same ticket.
            $locked = DB::select('SELECT id FROM tickets WHERE id = ? FOR UPDATE SKIP LOCKED', [$ticketId]);
            if ($locked === [] || $this->parked->due($this->waitMinutes, self::STREAK_LIMIT, 1, $ticketId) === []) {
                return null;   // somebody else has it, or it is no longer due (taken, routed, closed)
            }
            $ticket = Ticket::query()->find($ticketId);
            if (! $ticket instanceof Ticket) {
                return null;
            }
            // The ticket's OWN data, never the default queue it lies in.
            $own = $this->parked->ownPlace($ticketId);
            $connection = DB::table('conversations')->where('id', $ticket->conversation_id)->value('channel_ref_id');

            $layIn = $ticket->getAttribute('queue_id');
            $result = $this->pipeline->route($ticket, 'availability', [
                'explicit_department_id' => $own['department_id'] ?? null,
                'explicit_queue_id' => $own['queue_id'] ?? null,
                'connection_id' => is_string($connection) ? $connection : null,
                'retry_after_engine_error' => true,
            ]);
            if ($result['outcome'] !== 'parked_error' && is_string($layIn) && $result['queue_id'] !== $layIn) {
                $this->waiting->remove($layIn, $ticketId);   // it went to its own queue: never on two screens
            }

            return $result['outcome'];
        });
    }
}
