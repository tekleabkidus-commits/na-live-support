<?php

declare(strict_types=1);

namespace App\Jobs\Sms\Consumers;

use App\Domain\Sms\Catalog\SendableEvent;
use Illuminate\Support\Facades\DB;

/**
 * `ticket.resolved` → the `ticket_resolved` SMS (A-8: the transition service's
 * event doubles as the signal — no second event exists). Reads: tenant_id,
 * ticket_id, conversation_id, actor_type (`doc14.json` pins them).
 *
 * Carried out late, after a reopen, it sends nothing: the ticket is not resolved any more (closed by
 * a merge is not resolved either), and the next resolution has an event of its own.
 */
final class TicketResolvedSms extends SmsEventConsumer
{
    public function handle(): void
    {
        $consumed = $this->consumedEvent(['ticket.resolved']);
        if ($consumed === null || ! $this->toggleOn(SendableEvent::TicketResolved) || $this->alreadyProduced()) {
            return;
        }
        $ticketId = $consumed['payload']['ticket_id'];
        if (! is_string($ticketId)) {
            return;
        }

        if (DB::table('tickets')->where('id', $ticketId)->whereIn('status', ['resolved', 'closed'])->whereNull('merged_into')->doesntExist()) {
            $this->overtaken('ticket.resolved', ['ticket_id' => $ticketId]);

            return;
        }

        $this->enqueueForTicket(SendableEvent::TicketResolved, $ticketId);
    }
}
