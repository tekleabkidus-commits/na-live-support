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
 * A transfer that is carried out late, after a transfer to another department, does nothing: the newer one has an
 * event of its own (TransferTicket is the only writer of the department). Inside one department the ticket stays where
 * something newer than this event put it. Two events of one ticket never run at the same moment.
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
        // Else the queue where the ticket lies is kept when the transfer itself named it, or something newer did. Without
        // that the order of FR-08 decides (the ticket's tag, then the default queue), also inside the same department.
        $named = $payload['named_queue_id'] ?? null;
        $kept = is_string($rgDepartmentId) || (is_string($named) && strtolower($named) === $queueId)
            || (is_string($queueId) && $this->chosenSince($ticket->identifier(), $queueId));
        $pipeline->route($ticket, 'transferred', [
            'explicit_department_id' => is_string($rgDepartmentId) ? $rgDepartmentId : $ticket->department_id,
            'explicit_queue_id' => $kept && is_string($queueId) ? $queueId : null,
        ]);
    }

    /**
     * Did something newer than this event choose the queue where the ticket lies? Either it was placed there (every
     * placement writes ticket.waiting), or it lay there already and was named again: by a transfer, or by a rule's
     * "assign", which leaves only a routing record then. An event is in the outbox until the relay was there.
     *
     * "Newer" is the order of the events' own ids (UUIDv7, C-11). A change of the ticket's row is announced while the row
     * is held, so for one ticket that is the order of the changes. What this transfer did itself is older than its event.
     * Only what is newer than the event is read, so the cost does not grow with the company's history.
     */
    private function chosenSince(string $ticketId, string $queueId): bool
    {
        /** @var object{chosen: bool} $row */
        $row = DB::selectOne(<<<'SQL'
            SELECT EXISTS (
                SELECT 1 FROM (SELECT id, name, payload FROM events
                               UNION ALL
                               SELECT event_id, name, payload FROM outbox WHERE relayed_at IS NULL) e
                 WHERE e.id > ? AND lower(e.payload->>'ticket_id') = ?
                   AND ((e.name = 'ticket.waiting' AND lower(e.payload->>'queue') = ?)
                        OR (e.name = 'ticket.transferred' AND lower(e.payload->>'named_queue_id') = ?))
            ) OR EXISTS (
                SELECT 1 FROM routing_decisions d
                 WHERE d.ticket_id = ? AND d.id > ? AND d.queue_id = ? AND d.trigger = 'automation'
            ) AS chosen
            SQL, [$this->eventId, $ticketId, $queueId, $queueId, $ticketId, $this->eventId, $queueId]);

        return $row->chosen;
    }
}
