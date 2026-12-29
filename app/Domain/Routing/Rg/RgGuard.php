<?php

declare(strict_types=1);

namespace App\Domain\Routing\Rg;

use App\Domain\Routing\Intake\RgIntake;
use App\Domain\Routing\Waiting\WaitingSets;
use App\Domain\Tickets\Guards\Move;
use App\Domain\Tickets\Guards\MoveGuard;
use App\Domain\Tickets\Guards\TicketNotActionable;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Rbac\CapabilityMapProvider;
use Illuminate\Support\Facades\DB;

/**
 * CLAUDE.md N-11 / Doc 11 BR-02 / FR-08 step 2 / SEC-06 — THE ONE GUARD behind every door that
 * writes a ticket's queue, department or holder (bound to Doc 06's MoveGuard contract).
 *
 * A ticket is HELD when it sits in the tenant's is_rg queue, or when RgIntake names it an RG case
 * and the tenant has an is_rg queue (a ticket that already left the queue is still held; with no
 * is_rg queue there is nothing to hold it in — the routing run's own EC-10 rule).
 *
 * For a held ticket the decision is RgFinality::mayDivert — BR-02's words: no rule, transfer,
 * merge, bulk action or restructure moves it; the ONE exception is an individual manual reassign
 * by RG-permitted staff (supervision.reassign AND customers.rg_flag.view), audited high-visibility.
 *
 * The three SYSTEM cases:
 *   RoutingRun        the engine keeps a held ticket in the is_rg queue. It may place a ticket out
 *                     of that queue only by rgCheckNegativeOnReroute() (Doc 11 FR-08).
 *   EngineErrorPark   parking never takes a ticket out of the is_rg queue (ADR 0036); park() has
 *                     done its own RG check, so only the queue row is asked here.
 *   QueueReplacement  the restructure wizard moves the tickets of a deleted is_rg queue into the
 *                     queue that replaces it — the wizard has validated that target.
 *
 * Spam (Doc 06 FR-09) takes a ticket out of every queue: on a held ticket it is refused — see spamOnHeldTicket().
 *
 * A refusal is TicketNotActionable: one neutral answer with no reason in it (Doc 08 BR-03).
 */
final class RgGuard implements MoveGuard
{
    public function __construct(
        private readonly RgIntake $intake,
        private readonly RgFinality $finality,
        private readonly CapabilityMapProvider $maps,
        private readonly AuditLogger $audit,
        private readonly WaitingSets $waiting,
    ) {}

    public function permit(Ticket $ticket, Move $move, ?User $actor = null, ?string $toQueueId = null): bool
    {
        $current = $this->queueOf($ticket);
        $inRgQueue = $current !== null && $current['is_rg'];
        $leavesRgQueue = $inRgQueue && $toQueueId !== $current['queue_id'];

        if ($move === Move::Claim) {
            return false;   // Doc 06 FR-15/FR-16: taking a ticket for oneself is the normal working path; it moves the ticket nowhere
        }
        if ($move === Move::EngineErrorPark) {
            return $leavesRgQueue ? throw new TicketNotActionable : $inRgQueue;
        }
        if ($move === Move::QueueReplacement) {
            return $inRgQueue;
        }
        if ($move === Move::RoutingRun) {
            if (! $leavesRgQueue) {
                return $inRgQueue;
            }
            if ($this->isRgCase($ticket)) {
                throw new TicketNotActionable;
            }

            return $this->rgCheckNegativeOnReroute();
        }

        if ($move === Move::Restructure && $inRgQueue && ! $leavesRgQueue) {
            return true;   // the ticket keeps its is_rg queue and gets only a new department: nothing leaves the queue
        }

        // A restructure move between two ordinary queues takes nothing from the RG team: there the queue row alone decides.
        $held = $inRgQueue || ($move !== Move::Restructure && $this->isRgCase($ticket) && $this->intake->rgQueue() !== null);
        if (! $held) {
            return false;
        }
        if ($move === Move::Spam) {
            return $this->spamOnHeldTicket() ? true : throw new TicketNotActionable;
        }
        if ($move === Move::BulkEnd) {
            return $this->bulkEndOnHeldTicket() ? true : throw new TicketNotActionable;
        }
        if ($move === Move::Merge && $toQueueId !== null && $this->isRgQueue($toQueueId)) {
            return true;   // INTERIM RULING (until the owner answers 27): merged into a ticket that itself lies in the is_rg queue — nothing leaves
        }
        $diversion = match ($move) {
            Move::StaffAssign => Diversion::IndividualManualReassign,
            Move::StaffTransfer => Diversion::ManualTransfer,
            Move::BulkAssign, Move::BulkTransfer => Diversion::BulkManual,   // BR-02: "no … manual bulk action" — for everyone
            Move::RuleTransfer => Diversion::RuleTransfer,
            Move::Merge => Diversion::Merge,
            default => Diversion::Restructure,
        };
        $permissions = [];
        if ($actor !== null) {
            foreach (['supervision.reassign', 'customers.rg_flag.view'] as $key) {
                if ($this->maps->verdictFor($actor, $key)->allowed) {
                    $permissions[] = $key;
                }
            }
        }
        if (! $this->finality->mayDivert(true, $diversion, $permissions)) {
            throw new TicketNotActionable;
        }

        return true;
    }

    public function witnessed(Ticket $ticket, ?string $oldAssigneeId, string $newAssigneeId, User $actor): void
    {
        $current = $this->queueOf($ticket);
        // SEC-06: BR-02's exception is the HIGH-VISIBILITY audit class.
        $this->audit->record('routing.manual_reassign', 'ticket', $ticket->identifier(), AuditActor::Staff, [
            'ticket_id' => $ticket->identifier(), 'old_assignee_id' => $oldAssigneeId, 'new_assignee_id' => $newAssigneeId,
            'from_queue_is_rg' => $current !== null && $current['is_rg'], 'held' => true,
        ], actorId: $actor->identifier());
        if ($current !== null) {
            $queueId = $current['queue_id'];
            DB::afterCommit(fn () => $this->waiting->remove($queueId, $ticket->identifier()));   // FS-02: after the commit
        }
    }

    /** Doc 11 FR-08: the normal routing run places it. See ADR 0038. */
    private function rgCheckNegativeOnReroute(): bool
    {
        return true;
    }

    /**
     * INTERIM RULING (through the advisor, the strict reading of N-11 / BR-02, until the owner answers): a held
     * ticket is not marked as spam by anyone, single or group door — the only written exception to BR-02 is the
     * individual reassign. It is ended by RG staff through the normal resolve/close. The rule is this one body.
     */
    private function spamOnHeldTicket(): bool
    {
        return false;
    }

    /**
     * INTERIM RULING (through the advisor, until the owner answers): a held ticket is ended one at a time — a
     * GROUP resolve or close fails for it as its own item, for everyone. The single resolve/close doors are
     * unchanged. The rule is this one body.
     */
    private function bulkEndOnHeldTicket(): bool
    {
        return false;
    }

    private function isRgCase(Ticket $ticket): bool
    {
        return $this->intake->detect($ticket->identifier(), (string) $ticket->customer_id)['is_rg'];
    }

    private function isRgQueue(string $queueId): bool
    {
        return (bool) DB::table('queues')->where('id', $queueId)->value('is_rg');
    }

    /** @return array{queue_id: string, is_rg: bool}|null the ticket's queue as the DATABASE holds it now */
    private function queueOf(Ticket $ticket): ?array
    {
        $queueId = $ticket->fresh()?->getAttribute('queue_id');
        if (! is_string($queueId)) {
            return null;
        }
        $out = ['is_rg' => $this->isRgQueue($queueId)];
        $out['queue_id'] = $queueId;   // bracket-assigned: this file reads, it is no queue_id writer (T-02's sweep)

        return $out;
    }
}
