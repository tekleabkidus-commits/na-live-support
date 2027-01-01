<?php

declare(strict_types=1);

namespace App\Domain\Tickets\Placement;

use App\Domain\Tickets\Guards\Move;
use App\Domain\Tickets\Guards\MoveGuard;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Events\EventPublisher;
use Illuminate\Support\Facades\DB;

/**
 * Doc 11 T-02 / A-49 — THE ONE WRITER OF tickets.queue_id (S11 STOP-A packet,
 * countersigned 2026-08-30; Doc 06's tree by design — routing never writes ticket rows).
 *
 * `queued_at` is NOT written here: the migrator-owned tickets_stamp_placement() trigger
 * (SCHEMA AMENDMENT 5 FLAG G) stamps it from the database clock when queue_id changes on
 * an unassigned ticket, and `routed_at` when an assignee arrives — the app cannot name
 * either column (R-19a). PlaceInQueueOneDoorTest is the static sweep with a positive
 * control: no other file under app/ writes queue_id.
 *
 * N-11 / Doc 11 BR-02: every placement names its Move and passes the bound MoveGuard first.
 *
 * THE DEPARTMENT COMES WITH THE QUEUE (Doc 11 FR-03: a queue belongs to exactly one department).
 * Without it a ticket that waits in a queue belongs to nobody's department: Team and Dept scope
 * (Doc 03 FR-03) never show it, and FR-15's check never lets routing give it to such a person.
 *
 * actor null = routing (system); a User = a staff queue change (Doc 06 FR-22's queue
 * half, called by TransferTicket when a transfer names a queue).
 */
final class PlaceInQueue
{
    public function __construct(private readonly EventPublisher $events, private readonly MoveGuard $guard) {}

    /** @throws \App\Domain\Tickets\Guards\TicketNotActionable when the bound guard refuses the move (N-11) */
    public function place(Ticket $ticket, string $queueId, ?User $actor, string $reason, Move $move): Ticket
    {
        return DB::transaction(function () use ($ticket, $queueId, $actor, $reason, $move): Ticket {
            // N-11: the one queue_id writer asks the one guard, every time, whoever calls.
            $this->guard->permit($ticket, $move, $actor, $queueId);

            /** @var object{department_id: string, is_rg: bool}|null $queue */
            $queue = DB::table('queues')->where('id', $queueId)->first(['department_id', 'is_rg']);
            $before = Ticket::query()->whereKey($ticket->identifier())->lock('FOR NO KEY UPDATE')->value('department_id');
            $place = ['queue_id' => $queueId, 'updated_at' => DB::raw('clock_timestamp()')];
            if ($before === null || ! $move->keepsDepartment($queue->is_rg ?? false)) {
                $place['department_id'] = $queue?->department_id;
            }
            Ticket::query()->whereKey($ticket->identifier())->update($place);
            $ticket->refresh();

            // FR-19: "ticket.waiting {queue, position}" — position null = placed, not yet
            // ranked; the dispatcher's ZSET rank follows in the same family (T-03).
            $this->events->publish('ticket.waiting', [
                'tenant_id' => $ticket->getAttribute('tenant_id'),
                'ticket_id' => $ticket->identifier(),
                'conversation_id' => $ticket->conversation_id,
                'queue' => $queueId,
                'position' => null,
                // Whoever counts by department needs the one it had: a placement can change it (Doc 15 EC-04).
                'old_department_id' => $before,
                'new_department_id' => $ticket->department_id,
            ]);

            // The reason and the actor travel on the routing record / the transfer audit,
            // never as a second audit action here (one act, one entry).
            unset($actor, $reason);

            return $ticket;
        });
    }

    /**
     * For a ticket that was placed before a placement took the department along: it gets the
     * department of the queue it already lies in. Nothing moves, so there is no Move to permit;
     * a department that somebody chose is left alone.
     *
     * @return bool whether the ticket had none
     */
    public function completeDepartment(string $ticketId): bool
    {
        return Ticket::query()->whereKey($ticketId)->whereNotNull('queue_id')->whereNull('department_id')->update([
            'department_id' => DB::table('queues')->whereColumn('queues.id', 'tickets.queue_id')->select('department_id'),
        ]) === 1;
    }
}
