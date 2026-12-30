<?php

declare(strict_types=1);

namespace App\Jobs\Routing;

use App\Domain\Inbox\ReadModels\ListLock;
use App\Domain\Routing\Pipeline\RoutingPipeline;
use App\Jobs\OutboxConsumer;
use App\Models\Ticket;
use Illuminate\Support\Facades\DB;

/**
 * Doc 11 FR-07 — DURABLE routing trigger for `ticket.transferred` (ADR 0011; contract fixture
 * fixtures/tickets/consumers/doc11.json). FR-07 "transferred (FR-22 Doc 06)" — the new department is explicit.
 *
 * IDEMPOTENT ON event_id (C-09): the event names the TICKET; the pipeline re-reads the row
 * and routes only a ticket that is open-family AND unassigned (a redelivery after a
 * successful assignment finds it assigned → no-op, no second record). Runs on the
 * `automation` family (ADR 0007's precedent).
 *
 * A transfer that is carried out late, after a newer one, does nothing: the newer one has an event of
 * its own (TransferTicket is the only writer of the department). Two events of one ticket never run at the
 * same moment, so the older one cannot place the ticket after the newer one did.
 */
final class TicketTransferredRouter extends OutboxConsumer
{
    /** The namespace of the lock: one transfer event of a ticket at a time. */
    public const ONE_AT_A_TIME = 0x72746F31;

    protected function queueFamily(): string
    {
        return 'automation';
    }

    public function handle(RoutingPipeline $pipeline): void
    {
        /** @var object{id: string, name: string, payload: string}|null $event */
        $event = DB::table('events')->where('id', $this->eventId)->first();
        if ($event === null) {
            return;
        }
        /** @var array<string, mixed> $payload */
        $payload = (array) json_decode($event->payload, true);
        $ticketId = $payload['ticket_id'] ?? null;
        if (! is_string($ticketId)) {
            return;
        }
        ListLock::hold(self::ONE_AT_A_TIME, strtolower($ticketId), fn () => $this->carryOut($pipeline, $ticketId, $payload));
    }

    /** @param array<string, mixed> $payload */
    private function carryOut(RoutingPipeline $pipeline, string $ticketId, array $payload): void
    {
        $newDepartmentId = $payload['new_department_id'] ?? null;
        $ticket = Ticket::query()->find($ticketId);
        if (! $ticket instanceof Ticket || $ticket->assignee_id !== null || ! in_array((string) $ticket->status, ['new', 'open', 'pending_customer', 'pending_internal', 'escalated'], true)) {
            return; // already assigned, or not open-family — nothing to route
        }
        if (! is_string($newDepartmentId) || $ticket->department_id !== strtolower($newDepartmentId)) {   // the event keeps the id as the caller wrote it
            $this->overtaken('ticket.transferred', ['ticket_id' => $ticketId]);

            return;
        }
        // N-11: staff cannot transfer a ticket out of an is_rg queue, so one that lies there came after the
        // transfer, or with it. It is offered to that queue's team and stays, whatever department it carries.
        $queueId = $ticket->getAttribute('queue_id');
        $rgDepartmentId = DB::table('queues')->where('id', $queueId)->where('is_rg', true)->whereNull('deleted_at')->value('department_id');
        // Else only a queue that the transfer itself named is kept, while the ticket still lies there. Without one
        // the order of FR-08 decides (the ticket's tag, then the default queue), also inside the same department.
        $named = $payload['named_queue_id'] ?? null;
        $kept = is_string($rgDepartmentId) || (is_string($named) && strtolower($named) === $queueId);
        $pipeline->route($ticket, 'transferred', [
            'explicit_department_id' => is_string($rgDepartmentId) ? $rgDepartmentId : $ticket->department_id,
            'explicit_queue_id' => $kept && is_string($queueId) ? $queueId : null,
        ]);
    }
}
