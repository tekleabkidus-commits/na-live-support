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
 */
final class SlaLifecycleConsumer extends OutboxConsumer
{
    private const OPEN_FAMILY = ['new', 'open', 'pending_customer', 'pending_internal', 'escalated'];

    public function handle(InstanceArmer $armer, StageLifecycle $stages): void
    {
        /** @var object{name: string, payload: string, occurred_at: string}|null $event */
        $event = DB::table('outbox')->where('event_id', $this->eventId)->first(['name', 'payload', 'occurred_at']);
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
                    $stages->onStaffReply($ticketId, $reply->created_at);
                }

                return;
            }
        }

        switch ($event->name) {
            case 'ticket.created':
                if (is_string($payload['ticket_id'] ?? null)) {
                    $armer->armForTicket($payload['ticket_id'], $this->eventId);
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
                        $stages->onCustomerMessage($ticketId, $occurredAt);
                    }
                    if (is_string($payload['conversation_id'] ?? null)) {
                        $stages->onConversationReachable($payload['conversation_id'], $occurredAt);
                    }
                }
                break;
            case 'ticket.status_changed':
                if (is_string($payload['ticket_id'] ?? null) && is_string($payload['old_status'] ?? null) && is_string($payload['new_status'] ?? null)) {
                    $stages->onStatusChanged($payload['ticket_id'], $payload['old_status'], $payload['new_status'], $occurredAt);
                }
                break;
            case 'ticket.priority_changed':
                if (is_string($payload['ticket_id'] ?? null) && is_string($payload['new_priority'] ?? null)) {
                    $stages->onPriorityChanged($payload['ticket_id'], $payload['new_priority']);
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
