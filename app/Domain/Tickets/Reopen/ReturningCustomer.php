<?php

declare(strict_types=1);

namespace App\Domain\Tickets\Reopen;

use App\Domain\Tickets\Creation\CreateTicket;
use App\Domain\Tickets\Creation\NewTicket;
use App\Domain\Tickets\Creation\TicketSource;
use App\Models\Conversation;
use App\Models\Ticket;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What becomes of the old ticket when a customer writes again and no ticket is open (Doc 06 FR-08,
 * FR-10, EC-09). One ladder for both askers: an ordinary message (TicketReopenConsumer) and "I want a
 * person" (Doc 05 FR-25, HandoffRequest).
 *
 *   1. latest resolved ticket → reopened, always (FR-10/BR-05: reopen beats duplicate)
 *   2. latest closed ticket → within EC-02's window reopened, beyond it a successor that names it
 *   3. TERMINAL spam → a fresh ticket (EC-09, A-17)
 *   4. nothing of these → null: the caller decides
 */
final class ReturningCustomer
{
    public function __construct(
        private readonly ReopenTicket $reopen,
        private readonly CreateTicket $create,
    ) {}

    /** @param string $askedBy the event id: a second run with it makes no second ticket (C-09) */
    public function takeUp(Conversation $conversation, string $messageId, string $askedBy): ?Ticket
    {
        $resolved = $this->latest($conversation, 'resolved', 'resolved_at');

        if ($resolved instanceof Ticket) {
            return $this->reopen->reopenFromCustomerMessage($resolved, $messageId);
        }

        $closed = $this->latest($conversation, 'closed', 'closed_at');

        if (! $closed instanceof Ticket || $closed->closed_at === null) {
            return $this->freshTicketAfterTerminalSpam($conversation, $askedBy);
        }

        // Beyond the window: "new ticket in the same conversation carrying a
        // previous_ticket_id link" (FR-08). Source is `automation` per filed
        // interpretation A-12 — FR-01's enum has no system/customer value, and this
        // door is a codified rule acting on its own, which is what that value names.
        // The successor starts unassigned; routing it is Doc 11's job from the
        // ticket.created event.
        return $this->reopen->reopenFromCustomerMessage($closed, $messageId) ?? $this->create->create(new NewTicket(
            conversation: $conversation,
            source: TicketSource::Automation,
            previousTicketId: $closed->identifier(),
            idempotencyKey: 'fr08:'.$askedBy,
        ));
    }

    /**
     * EC-09's fresh ticket (A-17): the conversation's thread ended in TERMINAL spam —
     * past its 7-day unmark window, in DB time — and the customer wrote anyway. "Spam
     * never blocks the conversation unless block was chosen", so the message opens a
     * FRESH ticket: UNLINKED (no previous_ticket_id — the spam row is excluded
     * traffic, and threading excluded history into a live ticket would smuggle it
     * back into view), source=automation (A-12's reasoning verbatim), idempotent on
     * the event id (C-09 — creation is not naturally idempotent).
     *
     * While the spam is still UNMARKABLE, deliberately nothing: a staff unmark
     * restores the prior ticket into the open slot (FR-10), and a ticket minted here
     * would collide with that restore.
     */
    private function freshTicketAfterTerminalSpam(Conversation $conversation, string $askedBy): ?Ticket
    {
        /** @var object{id: string}|null $terminal */
        $terminal = DB::selectOne(
            "SELECT id FROM tickets
              WHERE conversation_id = ?
                AND status = 'spam'
                AND NOT (linked_work AND origin_ticket_id IS NOT NULL)
                AND merged_into IS NULL
                AND spam_marked_at IS NOT NULL
                AND clock_timestamp() > spam_marked_at + make_interval(days => 7)
              ORDER BY spam_marked_at DESC, id DESC
              LIMIT 1",
            [$conversation->identifier()],
        );

        if ($terminal === null) {
            return null;
        }

        return $this->create->create(new NewTicket(
            conversation: $conversation,
            source: TicketSource::Automation,
            idempotencyKey: 'ec09:'.$askedBy,
        ));
    }

    /**
     * The reopen candidate: the most recent NON-SPLIT, NON-MERGED ticket in the given
     * state, by its own transition stamp (DB time, C-11; id as the same-microsecond
     * tiebreak — the R-23 family principle). Split targets are FR-21's parallel
     * track and never the conversation's primary thread; merged-away rows are frozen
     * behind their permanent banner (A-14) — a reply lands as a message and the
     * surviving ticket is where the follow-up belongs.
     */
    private function latest(Conversation $conversation, string $status, string $stampColumn): ?Ticket
    {
        /** @var Ticket|null $ticket */
        $ticket = Ticket::query()
            ->where('conversation_id', $conversation->identifier())
            ->where('status', $status)
            ->whereNot(static fn (Builder $split) => $split->where('linked_work', true)->whereNotNull('origin_ticket_id'))
            ->whereNull('merged_into')
            ->orderByDesc($stampColumn)
            ->orderByDesc('id')
            ->first();

        return $ticket;
    }
}
