<?php

declare(strict_types=1);

namespace App\Domain\Tickets\Transfer;

use App\Domain\Tickets\Guards\Move;
use App\Domain\Tickets\Guards\MoveGuard;
use App\Domain\Tickets\Transitions\TransitionRefused;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Database\OwnRow;
use App\Support\Events\EventPublisher;
use App\Support\Rbac\CapabilityMapProvider;
use App\Support\Rbac\Scopes\MembershipSource;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * FR-22's transfer: a department/queue change under `tickets.department.change`,
 * status untouched — "re-routes per Doc 11, resets assignee unless the target
 * department retains them, emits ticket.transferred".
 *
 * SEC-01 ON THE DESTINATION: "moving work cannot smuggle visibility." The actor's
 * scope is asked about the DESTINATION, by level:
 *   All        anywhere
 *   Own        only a ticket that stays THEIRS — the actor is its assignee and
 *              survives retention (their Own scope follows the assignment, so the
 *              destination cannot take the ticket out of their sight)
 *   Team/Dept  the department must be one their own ticket scope reaches
 *
 * RETENTION IS THE SAME QUESTION asked about the ASSIGNEE: would they still see the
 * ticket in the new department? If not, the ticket goes back to the queue, and FR-15's
 * ticket.assigned {old, null} goes out beside the transfer.
 *
 * The router (Doc 11 FR-07) hears ticket.transferred and routes a ticket without an
 * assignee: into the queue that was chosen here, else the department's own. The SLA
 * instance keeps its original targets unless Doc 12's policy says re-target.
 */
final class TransferTicket
{
    public function __construct(
        private readonly CapabilityMapProvider $verdicts,
        private readonly MembershipSource $membership,
        private readonly EventPublisher $events,
        private readonly AuditLogger $audit,
        private readonly \App\Domain\Tickets\Placement\PlaceInQueue $placement,
        private readonly MoveGuard $guard,
    ) {}

    /**
     * @param  string|null  $queueId  FR-22's queue half (S11 STOP-A packet): when a transfer names a
     *                                queue, PlaceInQueue — the one queue_id writer — places it inside
     *                                this transaction; null leaves the choice to routing (Doc 11 FR-07).
     */
    public function transfer(Ticket $ticket, string $departmentId, User $actor, ?string $queueId = null, Move $move = Move::StaffTransfer): Ticket
    {
        if (! $this->verdicts->verdictFor($actor, 'tickets.department.change')->allowed) {
            throw new DomainException('tickets.department.change is required (FR-22).');
        }

        if (trim($departmentId) === '') {
            throw new DomainException('a transfer names a destination department (FR-22).');
        }
        $this->assertKnown($departmentId, $queueId);
        if ($queueId !== null && $move === Move::StaffTransfer && DB::table('queues')->where('id', $queueId)->value('department_id') !== $departmentId) {
            throw new TransitionRefused('queue_not_found', 'unknown queue'); // a queue of another department is not there
        }

        if (! $this->destinationInScope($actor, $ticket, $departmentId)) {
            throw new TransitionRefused(
                'target_out_of_scope',
                'the destination department is outside your scope (SEC-01) — moving work cannot smuggle visibility.',
            );
        }

        return $this->perform($ticket, $departmentId, $actor, null, $queueId, $move);
    }

    /**
     * PACKET P-DOORS clause 1 (S12, countersigned at the batch-B acceptance):
     * the SYSTEM transfer — Doc 12 FR-03's arm. No User travels (the
     * TransitionContext misattribution law); the SEC-01 activator floor is the
     * rule's own gate; staff scope is a staff concept and does not apply to a
     * tenant-scoped rule (stated). Events/audits carry actor system + rule_ref.
     */
    public function transferBySystem(Ticket $ticket, string $departmentId, string $ruleRef, ?string $queueId = null): Ticket
    {
        if (trim($departmentId) === '') {
            throw new DomainException('a transfer names a destination department (FR-22).');
        }
        $this->assertKnown($departmentId, $queueId);
        if ($queueId !== null) {
            // Doc 11 FR-03: a queue belongs to one department, and the ticket takes it (PlaceInQueue). So that is the
            // destination that decides whether the assignee stays, and that the event and the audit entry name.
            /** @var string $departmentId */
            $departmentId = DB::table('queues')->where('id', $queueId)->value('department_id');
        }

        return $this->perform($ticket, $departmentId, null, $ruleRef, $queueId, Move::RuleTransfer);
    }

    private function perform(Ticket $ticket, string $departmentId, ?User $actor, ?string $ruleRef, ?string $queueId, Move $move): Ticket
    {
        // N-11 / Doc 11 BR-02: the department writer asks the one guard before anything is read or written.
        $this->guard->permit($ticket, $move, $actor, $queueId);

        // A second press of the same button: the ticket is there already. No second event, no second entry.
        if ($move === Move::StaffTransfer && $ticket->department_id === $departmentId
            && ($queueId === null || $queueId === $ticket->getAttribute('queue_id'))) {
            return $ticket;
        }

        $oldDepartmentId = $ticket->department_id;
        $assigneeId = $ticket->assignee_id;
        $retained = $assigneeId !== null && $this->assigneeRetained($assigneeId, $departmentId);

        return DB::transaction(function () use ($ticket, $departmentId, $actor, $ruleRef, $oldDepartmentId, $assigneeId, $retained, $queueId, $move): Ticket {
            $update = ['department_id' => $departmentId, 'updated_at' => DB::raw('clock_timestamp()')];

            if ($assigneeId !== null && ! $retained) {
                $update['assignee_id'] = null;
            }

            Ticket::query()->whereKey($ticket->identifier())->update($update);
            $ticket->refresh();

            if ($queueId !== null && $queueId !== $ticket->getAttribute('queue_id')) {   // the same queue: nothing to place
                $this->placement->place($ticket, $queueId, $actor, 'transfer', $move);
            }

            if ($assigneeId !== null && ! $retained) {
                // FR-15: "every change emits ticket.assigned" — the reset is a change.
                $this->events->publish('ticket.assigned', [
                    'tenant_id' => $ticket->getAttribute('tenant_id'),
                    'ticket_id' => $ticket->identifier(),
                    'conversation_id' => $ticket->conversation_id,
                    'old_assignee_id' => $assigneeId,
                    'new_assignee_id' => null,
                    'by' => $actor?->identifier(),
                ]);

                $this->audit->record(
                    actionKey: 'ticket.assigned',
                    entity: 'ticket',
                    entityId: $ticket->identifier(),
                    actorType: $actor instanceof User ? AuditActor::Staff : AuditActor::System,
                    payload: [
                        'ticket_id' => $ticket->identifier(),
                        'old_assignee_id' => $assigneeId,
                        'new_assignee_id' => null,
                    ] + ($ruleRef === null ? [] : ['rule_ref' => $ruleRef]),
                    actorId: $actor?->identifier(),
                );
            }

            $this->events->publish('ticket.transferred', [
                'tenant_id' => $ticket->getAttribute('tenant_id'),
                'ticket_id' => $ticket->identifier(),
                'conversation_id' => $ticket->conversation_id,
                'old_department_id' => $oldDepartmentId,
                'new_department_id' => $departmentId,
                'assignee_retained' => $retained,
                'actor_type' => $actor instanceof User ? 'staff' : 'system',
                'actor_id' => $actor?->identifier(),
            ]);

            $this->audit->record(
                actionKey: 'ticket.transferred',
                entity: 'ticket',
                entityId: $ticket->identifier(),
                actorType: $actor instanceof User ? AuditActor::Staff : AuditActor::System,
                payload: [
                    'ticket_id' => $ticket->identifier(),
                    'old_department_id' => $oldDepartmentId,
                    'new_department_id' => $departmentId,
                    'assignee_retained' => $retained,
                ] + ($ruleRef === null ? [] : ['rule_ref' => $ruleRef]),
                actorId: $actor?->identifier(),
            );

            return $ticket;
        });
    }

    /** The ids are looked up before the move, so an unknown one is refused in one way at every door (C-10). */
    private function assertKnown(string $departmentId, ?string $queueId = null): void
    {
        if (! OwnRow::exists('departments', $departmentId)) {
            throw new TransitionRefused('department_not_found', 'unknown department');
        }
        if ($queueId !== null && ! OwnRow::exists('queues', $queueId)) {
            throw new TransitionRefused('queue_not_found', 'unknown queue');
        }
    }

    /**
     * SEC-01, for the page: which of these departments this person may move this ticket to, and
     * whether its assignee stays there. The same two questions transfer() asks, so the dialog can
     * never offer, or promise, what the door does not do.
     *
     * @param  list<string>  $departmentIds
     * @return array<string, bool> department id => the assignee keeps the ticket
     */
    public function destinations(Ticket $ticket, User $actor, array $departmentIds): array
    {
        $out = [];
        foreach ($departmentIds as $departmentId) {
            if ($this->destinationInScope($actor, $ticket, $departmentId)) {
                $out[$departmentId] = $ticket->assignee_id !== null && $this->assigneeRetained($ticket->assignee_id, $departmentId);
            }
        }

        return $out;
    }

    private function destinationInScope(User $actor, Ticket $ticket, string $departmentId): bool
    {
        return match ($this->verdicts->mapFor($actor)->scopeFor('tickets')) {
            'Own' => $ticket->assignee_id === $actor->identifier() && $this->assigneeRetained($actor->identifier(), $departmentId),
            default => $this->seesDepartment($actor, $departmentId),
        };
    }

    private function assigneeRetained(string $assigneeId, string $departmentId): bool
    {
        $assignee = User::query()->find($assigneeId);

        if (! $assignee instanceof User || $assignee->isDisabled()) {
            return false;
        }

        // Own follows the assignment (A-11).
        return $this->verdicts->mapFor($assignee)->scopeFor('tickets') === 'Own' || $this->seesDepartment($assignee, $departmentId);
    }

    /** Does this person's ticket scope reach that department? Team reaches through the team's queues, as TicketScope reads it. */
    public function seesDepartment(User $user, string $departmentId): bool
    {
        return match ($this->verdicts->mapFor($user)->scopeFor('tickets')) {
            'All' => true,
            'Team' => in_array($departmentId, $this->membership->teamReachDepartmentIdsFor($user), true),
            'Dept' => in_array($departmentId, $this->membership->departmentIdsFor($user), true),
            default => false,
        };
    }
}
