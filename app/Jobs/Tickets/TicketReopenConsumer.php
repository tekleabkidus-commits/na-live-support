<?php

declare(strict_types=1);

namespace App\Jobs\Tickets;

use App\Domain\Ai\Pipeline\TicketlessSweep;
use App\Domain\Conversations\Inbound\CustomerInbound;
use App\Domain\Conversations\Inbound\SelfService;
use App\Domain\Tickets\Creation\CreateTicket;
use App\Domain\Tickets\Reopen\ReopenTicket;
use App\Domain\Tickets\Reopen\ReturningCustomer;
use App\Jobs\OutboxConsumer;
use App\Models\Conversation;
use Illuminate\Support\Facades\DB;

/**
 * ADR 0011's first durable consumer: message.received → FR-08.
 *
 * "A customer reply must reopen its ticket even if a worker dies mid-flight" — so this
 * runs on a queue (durability from dispatch), carries ONLY the event id, and re-reads
 * everything else under its own tenant context. FS-02's catch-up is the queue's
 * re-drive: die between persist and reopen and the attempt's transaction rolled back
 * whole, so the re-driven run finds the world exactly as the first one did.
 *
 * IDEMPOTENCY ON event_id (C-09), BY STATE AND BY KEY — not by a processed-events
 * ledger:
 *
 *   reopen half     keyed off CURRENT state: a second delivery finds the conversation
 *                   holding an open-family ticket (the one the first delivery
 *                   reopened) and does nothing. A staff transition racing us is the
 *                   same read, same answer.
 *   successor half  creation is NOT naturally idempotent — two deliveries would mint
 *                   two tickets — so it rides FR-13's idempotency key, derived from
 *                   the event id. The winner's row is every redelivery's answer.
 *
 * THE DECISION LADDER (all Doc 06; steps 2 to 4 are ReturningCustomer's):
 *   1. open-family ticket exists → nothing to do (the message lands in it; FR-10)
 *   2. latest resolved ticket → reopen unconditionally (FR-10/BR-05: reopen beats
 *      duplicate) — this is also FR-07's cancel path: leaving `resolved` disarms the
 *      auto-close timer in the transition's own transaction (EC-01's other half)
 *   3. latest closed ticket → within EC-02's window: reopen; beyond: successor with
 *      previous_ticket_id (FR-08)
 *   4. latest ticket is TERMINAL spam (spam_marked_at + 7 d passed) → a FRESH ticket
 *      (EC-09: "the customer's next message opens a fresh ticket — spam never blocks
 *      the conversation"), unlinked and source=automation (A-17); while the spam is
 *      still UNMARKABLE the message just lands — minting a ticket there would
 *      collide with the unmark's restore (FR-10)
 *   5. nothing eligible (no tickets, or only unmarkable spam) → nothing: ticket
 *      CREATION on plain inbound traffic is Doc 09's handoff decision, never
 *      automatic here
 */
final class TicketReopenConsumer extends OutboxConsumer
{
    /**
     * Reopen beats duplicate (BR-05), and ClassifyInboundMessage makes a new ticket when no other is open. So after a short
     * outage of the database this job has to be tried first. Tries planned at 0, 0, 1, 4, 5, 6, 7 and 8 seconds. A worker
     * that lost the database starts anew: measured with real workers, a wait of 1 second takes 1, a longer one about 4, and
     * the tries of ClassifyInboundMessage are about 5, 9 and 13 seconds after the message. One of these stands before each.
     */
    public int $tries = 8;

    /** @var list<int> */
    public array $backoff = [0, 1, 3, 1, 1, 1, 1];

    /**
     * Set by TicketlessSweep only: this copy stands in for a lost one. It looks again before it acts, so a ticket that
     * was opened and ended in the meantime is not opened a second time.
     */
    public bool $onlyIfStillWaiting = false;

    protected function queueFamily(): string
    {
        return 'automation';
    }

    public function handle(ReopenTicket $reopen, CreateTicket $create): void
    {
        /** @var object{name: string, payload: string}|null $event */
        $event = DB::table('events')->where('id', $this->eventId)->first();

        if ($event === null || $event->name !== 'message.received') {
            return;
        }

        /** @var array{message_id: string, conversation_id: string} $payload */
        $payload = json_decode($event->payload, true, 512, JSON_THROW_ON_ERROR);

        // FR-08/FR-10/EC-09 all say "customer message". A reply the account owner types on the
        // phone (Doc 05 FR-11) reopens nothing and opens nothing. That includes a RESOLVED
        // ticket: EC-08 lets a staff reply reopen it, but only after a question on the screen,
        // which a phone cannot show (owner ruling 2026-12-28).
        if (! CustomerInbound::wrote($payload['message_id'])) {
            return;
        }

        // The channel's self-service answers this one. Also "I want a person": the job that carries
        // that out climbs the same ladder itself, so that the customer gets one answer.
        if (SelfService::markOf($payload['message_id']) !== null) {
            return;
        }

        if ($this->onlyIfStillWaiting && ! TicketlessSweep::stillWaits($payload['message_id'], aiAnswerStops: false)) {
            return;
        }

        // A later try comes seconds after the message. When its ticket ended since then, a person had the message.
        if ($this->attempts() > 1 && TicketlessSweep::ticketEndedAfter($payload['message_id'])) {
            return;
        }

        /** @var Conversation|null $conversation */
        $conversation = Conversation::query()->find($payload['conversation_id']);

        if ($conversation === null || $conversation->open_ticket_id !== null) {
            return;
        }

        (new ReturningCustomer($reopen, $create))->takeUp($conversation, $payload['message_id'], $this->eventId);
    }
}
