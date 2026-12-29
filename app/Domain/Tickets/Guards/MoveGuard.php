<?php

declare(strict_types=1);

namespace App\Domain\Tickets\Guards;

use App\Models\Ticket;
use App\Models\User;

/**
 * The ONE question every door that writes a ticket's queue, department or holder asks before it
 * writes. Doc 06 owns the call sites and this contract; Doc 11 binds the rule behind it (the
 * AssignmentCapacity pattern — the ticket tree does not import the routing tree).
 */
interface MoveGuard
{
    /**
     * @param  ?string  $toQueueId  the queue the act would place the ticket in, when it names one
     * @return bool true when the ticket is a held one and this act is the permitted exception
     *              (the caller then calls witnessed()); false for an ordinary ticket
     *
     * @throws TicketNotActionable when the act is refused
     */
    public function permit(Ticket $ticket, Move $move, ?User $actor = null, ?string $toQueueId = null): bool;

    /** The permitted exception happened: write its attributed, high-visibility audit entry. */
    public function witnessed(Ticket $ticket, ?string $oldAssigneeId, string $newAssigneeId, User $actor): void;
}
