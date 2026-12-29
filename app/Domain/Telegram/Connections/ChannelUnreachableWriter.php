<?php

declare(strict_types=1);

namespace App\Domain\Telegram\Connections;

use App\Domain\Tickets\Timers\TicketTimers;
use App\Models\Conversation;
use App\Models\Ticket;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * FR-10 (inherited row 2): on a connection revoke, the open tickets on that
 * connection's conversations are flagged `channel_unreachable`, the outbound
 * lane freezes (via Doc 04's existing non-retryable classification — the send
 * path reads the flag), and the rescue view's DATA is prepared (Doc 07
 * renders it).
 *
 * ORTHOGONALITY (the whole point, and Doc 06's tests pin it): flagging
 * channel_unreachable changes ANSWERS, never STATE. This writer touches ONLY
 * the `channel_unreachable` boolean — it emits no ticket transition, no
 * ticket.status_changed, nothing that moves a ticket through its machine. A
 * human still decides; the flag just refuses the AUTOMATED resolve/close
 * (BR-07, enforced in TicketTransitionService).
 */
final class ChannelUnreachableWriter
{
    public function __construct(private readonly TicketTimers $timers) {}

    public function onRevoked(string $botId, string $connectionId): int
    {
        // The conversations on this connection.
        $conversationIds = DB::table('conversations')
            ->where('channel', 'telegram')
            ->where('business_connection_id', $connectionId)
            ->pluck('id');

        if ($conversationIds->isEmpty()) {
            return 0;
        }

        // Flag OPEN tickets only (the non-terminal family). A pure column
        // write — no status column is read or written, so no transition can
        // fire (Doc 06 EC-10 orthogonality).
        return DB::table('tickets')
            ->whereIn('conversation_id', $conversationIds)
            ->whereIn('status', ['new', 'open', 'pending_customer', 'pending_internal', 'escalated'])
            ->update([
                'channel_unreachable' => true,
                'updated_at' => DB::raw('clock_timestamp()'),
            ]);
    }

    /**
     * The connection is active again (an admin confirmed it, or a paused one resumed): the
     * tickets of its conversations can be answered. ANY status — a resolved ticket keeps its
     * mark, and a later customer message would reopen it locked.
     *
     * The mark also held a resolved ticket's auto-close (BR-07): the sweep dropped its timer and
     * left the deadline in the column. Nothing else puts the timer back.
     */
    public function clear(string $connectionId): int
    {
        $conversationIds = Conversation::query()
            ->where('channel', 'telegram')
            ->where('business_connection_id', $connectionId)
            ->select('id');
        $held = Ticket::query()->whereIn('conversation_id', $conversationIds)
            ->where('channel_unreachable', true)->where('status', 'resolved')->whereNotNull('auto_close_at')
            ->get();

        $cleared = $this->unmark($conversationIds);

        DB::afterCommit(function () use ($held): void {
            foreach ($held as $ticket) {
                $this->timers->add($this->timers->member($ticket), (int) $ticket->auto_close_at?->format('Uu'));
            }
        });

        return $cleared;
    }

    /**
     * After a reconnect Telegram gives a NEW connection id, so clear() finds nothing until the
     * conversation moves to it — which the customer's next message does. Called inside that
     * message's transaction, whether the conversation moved now or earlier.
     *
     * Only an ACTIVE connection proves the line works. The router checked that before the message
     * was queued; the state can change since, so it is read again here. The shared lock makes a
     * disconnect that is being saved at this moment go first.
     */
    public function onCustomerMessage(Conversation $conversation, string $connectionId): int
    {
        $marked = Ticket::query()
            ->where('conversation_id', $conversation->identifier())
            ->where('channel_unreachable', true)
            ->exists();
        if (! $marked) {
            return 0; // nearly every message: no lock is taken
        }

        $state = DB::table('telegram_business_connections')
            ->where('tenant_id', $conversation->getAttribute('tenant_id'))
            ->where('bot_id', $conversation->getAttribute('channel_ref_id'))
            ->where('connection_id', $connectionId)
            ->sharedLock()
            ->value('state');

        return $state === 'active' ? $this->unmark([$conversation->identifier()]) : 0;
    }

    /** @param Builder<Conversation>|list<string> $conversationIds */
    private function unmark(Builder|array $conversationIds): int
    {
        return Ticket::query()
            ->whereIn('conversation_id', $conversationIds)
            ->where('channel_unreachable', true)
            ->update([
                'channel_unreachable' => false,
                'updated_at' => DB::raw('clock_timestamp()'),
            ]);
    }
}
