<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Outbound;

use App\Domain\Conversations\Adapters\AdapterRegistry;
use App\Domain\Conversations\Storage\MessageRepository;
use App\Domain\Customers\Blocking\CustomerSendGuard;
use App\Jobs\Conversations\EnqueueOutboundLane;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * FR-13's manual retry: failed(final) → queued, by a person holding `tickets.reply`.
 *
 * The same row goes back, under its own idempotency key — never a copy. For a split text
 * (Doc 05 EC-09) the failed part goes back together with the later parts still waiting
 * behind it, so sending RESUMES at the failed part and the parts already sent stay sent.
 */
final class RetryOutbound
{
    public function __construct(
        private readonly MessageRepository $messages,
        private readonly DeliveryStateMachine $machine,
        private readonly AdapterRegistry $registry,
        private readonly CustomerSendGuard $customerGuard,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @throws DomainException the conversation or the customer is blocked
     * @throws MessageNotFailed the row is not in failed(final) — sent, waiting, or already retried
     */
    public function retry(Conversation $conversation, Message $message, User $actor): Message
    {
        // The same two refusals composing has (BR-02, Doc 08 T-06): a retry is a send.
        if ($conversation->state === 'blocked') {
            throw new DomainException('conversation_blocked: no outbound to a blocked conversation, no exceptions (BR-02).');
        }

        if ($this->customerGuard->refuses($conversation->customer_id)) {
            throw new DomainException('customer_blocked: this customer is blocked on every channel — nothing can be sent (Doc 08 FR-18/T-06).');
        }

        if ($message->direction !== 'out' || $message->delivery_state !== DeliveryState::FailedFinal->value) {
            throw new MessageNotFailed;
        }

        /** @var list<string> $later the parts behind it that wait */
        $later = DB::transaction(function () use ($message, $actor): array {
            $reason = $message->delivery_error['reason'] ?? null;

            try {
                // An empty error: a manual retry gets all the sends of FR-13 again, not the last one.
                $this->machine->transition($message, DeliveryState::Queued, []);
            } catch (IllegalDeliveryTransition) {
                throw new MessageNotFailed; // two people pressed retry; the other one won
            }

            $this->audit->record(
                actionKey: 'conversation.message_retried',
                entity: 'message',
                entityId: $message->identifier(),
                actorType: AuditActor::Staff,
                actorId: $actor->identifier(),
                payload: ['conversation_id' => $message->conversation_id, 'message_id' => $message->identifier(), 'failed_reason' => $reason],
            );

            $position = $message->splitPosition()['index'] ?? 0;
            $later = [];
            foreach ($this->messages->splitParts($message) as $part) {
                if (($part->splitPosition()['index'] ?? 0) > $position && $part->delivery_state === DeliveryState::Queued->value) {
                    // The empty error is the mark of a manual retry (LaneRepair), and the later parts belong to it.
                    $this->messages->moveDeliveryState($part, DeliveryState::Queued->value, DeliveryState::Queued->value, []);
                    $later[] = $part->identifier();
                }
            }

            return $later;
        });

        EnqueueOutboundLane::dispatch($conversation->identifier(), $message->identifier(), $later)
            ->onQueue($this->registry->outboundFamily($conversation->channel));

        return $message;
    }
}
