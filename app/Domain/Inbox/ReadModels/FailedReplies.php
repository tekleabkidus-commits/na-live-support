<?php

declare(strict_types=1);

namespace App\Domain\Inbox\ReadModels;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Which staff replies never reached the customer, and which ticket they belong to — read from the
 * messages every time, never counted from events (the projector's posture, C-09).
 *
 * A failure stops counting when somebody deals with it: the reply is sent again (it leaves
 * `failed_final`), or staff WRITE a newer reply after it failed. A reply that was already waiting
 * in the lane does not count as dealing with it: its author did not know.
 *
 * Staff replies only: a note never leaves the platform (N-04), and nobody "wrote" an AI or system
 * message.
 */
final class FailedReplies
{
    /** The ticket's row shows the mark. */
    public function onTicket(string $ticketId, string $conversationId): bool
    {
        return in_array($ticketId, $this->ticketsIn($conversationId), true);
    }

    /** @return list<string> every ticket of the conversation whose row shows the mark */
    public function ticketsIn(string $conversationId): array
    {
        // failed_final_at is the database's own time (C-11). A failure from before it was recorded has
        // only the worker's failed_at, an older one no time at all: then any newer reply clears it.
        // The newer reply may be typed on the owner's phone: that one comes IN and has no delivery state.
        /** @var list<object{created_at: string}> $failures */
        $failures = DB::select(
            <<<'SQL'
                SELECT m.created_at
                  FROM messages m
                 WHERE m.conversation_id = ? AND m.direction = 'out' AND m.author_type = 'agent' AND NOT m.is_internal
                   AND m.delivery_state = 'failed_final' AND m.deleted_at IS NULL
                   AND NOT EXISTS (
                       SELECT 1 FROM messages n
                        WHERE n.conversation_id = m.conversation_id AND n.author_type = 'agent'
                          AND NOT n.is_internal AND n.delivery_state IS DISTINCT FROM 'canceled' AND n.deleted_at IS NULL
                          AND n.created_at > COALESCE((m.delivery_error->>'failed_final_at')::timestamptz, (m.delivery_error->>'failed_at')::timestamptz, m.created_at))
                SQL,
            [$conversationId],
        );

        $tickets = array_map(fn (object $failure): ?string => $this->ticketOf($conversationId, $failure->created_at), $failures);

        return array_values(array_unique(array_filter($tickets, is_string(...))));
    }

    /**
     * The ticket a reply answered: the one that was there when it was written and was not yet done
     * — SlaLifecycleConsumer::ticketAnsweredBy's rule, so the clocks and the mark never name two
     * different tickets. Without one, the newest ticket that existed then, so a later ticket never gets
     * an old failure. Only a reply written before every ticket goes to the open or newest one.
     */
    public function ticketOf(string $conversationId, string $writtenAt): ?string
    {
        /** @var string|null $answered */
        $answered = DB::table('tickets')->where('conversation_id', $conversationId)->where('created_at', '<=', $writtenAt)
            ->where(fn (Builder $ticket): Builder => $ticket->whereIn('status', SystemViews::OPEN_FAMILY)
                ->orWhere(fn (Builder $done): Builder => $done->whereIn('status', ['resolved', 'closed'])->where('resolved_at', '>=', $writtenAt)))
            ->orderByDesc('created_at')->value('id');
        /** @var string|null $existing */
        $existing = $answered ?? DB::table('tickets')->where('conversation_id', $conversationId)->where('created_at', '<=', $writtenAt)
            ->orderByDesc('created_at')->value('id');
        if ($existing !== null) {
            return $existing;
        }

        /** @var string|null $current */
        $current = DB::table('conversations')->where('id', $conversationId)->value('open_ticket_id')
            ?? DB::table('tickets')->where('conversation_id', $conversationId)->orderByDesc('created_at')->orderByDesc('id')->value('id');

        return $current;
    }
}
