<?php

declare(strict_types=1);

namespace App\Jobs\Sla;

use App\Domain\Conversations\Inbound\CustomerInbound;
use App\Domain\Sla\Instances\InstanceArmer;
use App\Domain\Sla\Instances\StageLifecycle;
use App\Jobs\OutboxConsumer;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Doc 12 FR-09/FR-10 (ADR 0011) — THE durable SLA lifecycle consumer: arming
 * on creation, next_response on customer messages (EC-02's idempotent re-arm),
 * clears on staff public replies, pauses/reopen-re-arm on status flips,
 * retarget on priority flips (EC-03), the unreachable pause on the window
 * and connection events and on the customer's own message. Carries ONLY the event id; every fact re-read from rows (the
 * RollupConsumer posture); idempotent per handler (live-row uniques, open-pause
 * checks, the instance unique, a reply stops only the clocks it answered).
 *
 * AN EVENT CAN COME LATE (a try that failed, a queue that stood still), after newer ones were
 * carried out. So a handler asks the rows, one event of a ticket at a time:
 *   messages   a message that is answered, or older than the ticket, starts no clock; a reply that
 *              comes late, and a reopen, leave a clock to the first message that waits;
 *   status     this change and every later one are worked out together, in their order;
 *   priority   only the priority the ticket has now counts.
 */
final class SlaLifecycleConsumer extends OutboxConsumer
{
    private const OPEN_FAMILY = ['new', 'open', 'pending_customer', 'pending_internal', 'escalated'];

    public function handle(InstanceArmer $armer, StageLifecycle $stages): void
    {
        /** @var object{id: string, name: string, payload: string, occurred_at: string}|null $event */
        $event = DB::table('outbox')->where('event_id', $this->eventId)->first(['id', 'name', 'payload', 'occurred_at']);
        if ($event === null) {
            return;
        }
        /** @var array<string, mixed> $payload */
        $payload = json_decode($event->payload, true, 16, JSON_THROW_ON_ERROR);
        $occurredAt = $event->occurred_at;

        // A public staff reply stops the reply clocks by either road: sent from the workspace
        // (message.sent), or typed by the account owner on the phone, which arrives like any
        // inbound message (Doc 05 FR-11/BR-03; owner ruling 2026-12-28). It never starts one.
        if (in_array($event->name, ['message.sent', 'message.received'], true)) {
            $reply = $this->publicStaffReply($payload['message_id'] ?? null);
            if ($reply !== null) {
                $ticketId = $this->ticketAnsweredBy($reply);
                if ($ticketId !== null) {
                    $stages->oneAtATime($ticketId, function () use ($stages, $ticketId, $reply): void {
                        $stages->onStaffReply($ticketId, $reply->created_at);
                        $this->askForAnAnswer($stages, $ticketId);
                    });
                }

                return;
            }
        }

        switch ($event->name) {
            case 'ticket.created':
                if (is_string($payload['ticket_id'] ?? null)) {
                    $ticketId = $payload['ticket_id'];
                    $armer->armForTicket($ticketId, $this->eventId);
                    $stages->oneAtATime($ticketId, function () use ($stages, $ticketId, $event): void {
                        // What happened to the ticket before it had clocks.
                        $answeredAt = $this->lastAnswer($ticketId);
                        if ($answeredAt !== null) {
                            $stages->onStaffReply($ticketId, $answeredAt);
                        }
                        $this->askForAnAnswer($stages, $ticketId);
                        $this->statusSince($stages, $ticketId, $event->id);
                    });
                }
                break;
            case 'message.received':
                // "re-arms on each CUSTOMER message" (FR-09). The customer_id key says whose
                // chat it is, not who wrote: the owner's phone replies arrive here too.
                // A command or a menu press waits for no person: it proves the chat can be reached,
                // and starts no clock.
                if (CustomerInbound::wrote($payload['message_id'] ?? null)) {
                    $ticketId = CustomerInbound::asksSupport($payload['message_id'] ?? null)
                        ? $this->openTicketOf($payload['conversation_id'] ?? null)
                        : null;
                    if ($ticketId !== null) {
                        $stages->oneAtATime($ticketId, function () use ($stages, $ticketId, $payload, $occurredAt, $event): void {
                            if ($this->unanswered($ticketId)->where('m.id', $payload['message_id'])->doesntExist()) {
                                $this->overtaken('message.received', ['ticket_id' => $ticketId]);

                                return;
                            }
                            $stages->onCustomerMessage($ticketId, $occurredAt);
                            $this->statusSince($stages, $ticketId, $event->id);
                        });
                    }
                    if (is_string($payload['conversation_id'] ?? null)) {
                        $stages->onConversationReachable($payload['conversation_id'], $occurredAt);
                    }
                }
                break;
            case 'ticket.status_changed':
                if (is_string($payload['ticket_id'] ?? null)) {
                    $ticketId = $payload['ticket_id'];
                    $reopened = in_array($payload['old_status'] ?? null, ['resolved', 'closed'], true);
                    $stages->oneAtATime($ticketId, function () use ($stages, $ticketId, $event, $reopened): void {
                        if ($reopened) {
                            $this->askForAnAnswer($stages, $ticketId);   // the message that reopened it can have come before the reopen
                        }
                        $this->statusSince($stages, $ticketId, $event->id);
                    });
                }
                break;
            case 'ticket.priority_changed':
                if (is_string($payload['ticket_id'] ?? null) && is_string($payload['new_priority'] ?? null)) {
                    [$ticketId, $priority] = [$payload['ticket_id'], $payload['new_priority']];
                    $stages->oneAtATime($ticketId, function () use ($stages, $ticketId, $priority): void {
                        if (DB::table('tickets')->where('id', $ticketId)->value('priority') !== $priority) {
                            $this->overtaken('ticket.priority_changed', ['ticket_id' => $ticketId]);

                            return;
                        }
                        $stages->onPriorityChanged($ticketId, $priority);
                    });
                }
                break;
            case 'telegram.window.expired':
                if (is_string($payload['conversation_id'] ?? null)) {
                    $stages->onWindowExpired($payload['conversation_id'], $occurredAt);
                }
                break;
            case 'telegram.window.reopened':
                if (is_string($payload['conversation_id'] ?? null)) {
                    $stages->onConversationReachable($payload['conversation_id'], $occurredAt);
                }
                break;
            case 'telegram.connection.revoked':
                if (is_string($payload['connection_id'] ?? null)) {
                    $stages->onChannelLost($payload['connection_id'], $occurredAt);
                }
                break;
            case 'telegram.connection.active':
                if (is_string($payload['connection_id'] ?? null)) {
                    $stages->onChannelBack($payload['connection_id'], $occurredAt);
                }
                break;
        }
    }

    protected function queueFamily(): string
    {
        return 'automation';
    }

    /**
     * Starts next_response at the first customer message that waits for an answer, if one does (EC-02),
     * on the ticket a reply counts for: the chat's newest open one. On another one nobody would stop it.
     */
    private function askForAnAnswer(StageLifecycle $stages, string $ticketId): void
    {
        if ($this->openTicketOf(DB::table('tickets')->where('id', $ticketId)->value('conversation_id')) !== $ticketId) {
            return;
        }
        /** @var object{id: string, created_at: string, stored_from: string}|null $question */
        $question = $this->unanswered($ticketId)->orderBy('m.created_at')->orderBy('m.id')
            ->first(['m.id', 'm.created_at', DB::raw("(extract(epoch FROM m.created_at - interval '1 minute') * 1000)::bigint AS stored_from")]);
        if ($question === null) {
            return;
        }
        $stages->onCustomerMessage($ticketId, $question->created_at);
        // What the ticket's status did after the question, for a clock that starts only now. An outbox
        // id begins with its time in milliseconds, so the search starts shortly before the question.
        $asked = DB::table('outbox')->where('id', '>=', substr_replace(sprintf('%012x', $question->stored_from), '-', 8, 0).'-0000-0000-000000000000')
            ->where('name', 'message.received')->whereRaw("payload->>'message_id' = ?", [$question->id])->orderBy('id')->value('id');
        if (is_string($asked)) {
            $this->statusSince($stages, $ticketId, $asked);
        }
    }

    /**
     * The customer's messages (alias m) to this OPEN ticket that nobody answered yet. A message from
     * before the ticket is first_response's matter (Doc 06 FR-24).
     */
    private function unanswered(string $ticketId): Builder
    {
        return DB::table('messages as m')->join('tickets as t', 't.conversation_id', '=', 'm.conversation_id')
            ->where('t.id', $ticketId)->whereIn('t.status', self::OPEN_FAMILY)
            ->where('m.author_type', 'customer')->where('m.quarantined', false)->whereColumn('m.created_at', '>=', 't.created_at')
            ->when($this->lastAnswer($ticketId), static fn (Builder $message, string $answeredAt): Builder => $message->where('m.created_at', '>', $answeredAt));
    }

    /** When the newest public reply to this ticket was written that also went out, or was typed on the phone. */
    private function lastAnswer(string $ticketId): ?string
    {
        $writtenAt = DB::table('messages as m')->join('tickets as t', 't.conversation_id', '=', 'm.conversation_id')
            ->where('t.id', $ticketId)->whereColumn('m.created_at', '>=', 't.created_at')
            ->where('m.is_internal', false)->whereIn('m.author_type', ['agent', 'ai'])
            ->where(static fn (Builder $message): Builder => $message->where('m.direction', 'in')->orWhereIn('m.delivery_state', ['sent', 'delivered']))
            ->max('m.created_at');

        return is_string($writtenAt) ? $writtenAt : null;
    }

    /** The ticket's status changes from this outbox row on, in their order. */
    private function statusSince(StageLifecycle $stages, string $ticketId, string $outboxId): void
    {
        /** @var list<object{payload: string, occurred_at: string}> $rows */
        $rows = DB::table('outbox')->where('id', '>=', $outboxId)->where('name', 'ticket.status_changed')
            ->whereRaw("payload->>'ticket_id' = ?", [$ticketId])->orderBy('id')->get(['payload', 'occurred_at'])->all();
        $changes = [];
        foreach ($rows as $row) {
            /** @var array{old_status: string, new_status: string} $status */
            $status = json_decode($row->payload, true, 16, JSON_THROW_ON_ERROR);
            $changes[] = ['old' => $status['old_status'], 'new' => $status['new_status'], 'at' => $row->occurred_at];
        }
        $first = array_shift($changes);
        if ($first !== null) {
            $stages->onStatusChanged($ticketId, $first['old'], $first['new'], $first['at'], $changes);
        }
    }

    private function openTicketOf(mixed $conversationId): ?string
    {
        if (! is_string($conversationId)) {
            return null;
        }
        $ticketId = DB::table('tickets')->where('conversation_id', $conversationId)
            ->whereIn('status', self::OPEN_FAMILY)
            ->orderByDesc('created_at')->value('id');

        return is_string($ticketId) ? $ticketId : null;
    }

    /**
     * FR-09's "staff public reply" (the AI's counts too, Doc 06 FR-24). The authors are the
     * messages.author_type CHECK values: a person on the staff is `agent`, there is no `staff`.
     * An internal note is written by an `agent` as well — is_internal is what keeps it out.
     *
     * @return object{conversation_id: string, created_at: string}|null
     */
    private function publicStaffReply(mixed $messageId): ?object
    {
        if (! is_string($messageId)) {
            return null;
        }
        /** @var object{conversation_id: string, created_at: string}|null $message */
        $message = DB::table('messages')->where('id', $messageId)
            ->where('is_internal', false)->whereIn('author_type', ['agent', 'ai'])
            ->first(['conversation_id', 'created_at']);

        return $message;
    }

    /**
     * The ticket this reply answered: it existed when the reply was written (Doc 06 FR-24 excludes
     * pre-ticket messages) and it was not resolved yet. With "send and resolve" (Doc 07 FR-21) the
     * ticket is already resolved when the channel accepts the message; the reply answered it all the same.
     *
     * @param  object{conversation_id: string, created_at: string}  $reply
     */
    private function ticketAnsweredBy(object $reply): ?string
    {
        $ticketId = DB::table('tickets')->where('conversation_id', $reply->conversation_id)
            ->where('created_at', '<=', $reply->created_at)
            ->where(static fn (Builder $ticket): Builder => $ticket
                ->whereIn('status', self::OPEN_FAMILY)
                ->orWhere(static fn (Builder $done): Builder => $done
                    ->whereIn('status', ['resolved', 'closed'])->where('resolved_at', '>=', $reply->created_at)))
            ->orderByDesc('created_at')->value('id');

        return is_string($ticketId) ? $ticketId : null;
    }
}
