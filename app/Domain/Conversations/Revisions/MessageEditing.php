<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Revisions;

use App\Domain\Conversations\Adapters\AdapterRegistry;
use App\Domain\Conversations\Adapters\CarriesFiles;
use App\Domain\Conversations\Adapters\ChannelAdapter;
use App\Domain\Conversations\Adapters\ChannelContext;
use App\Domain\Conversations\Adapters\DeliverablePayload;
use App\Domain\Conversations\Adapters\DeliveryFailureReason;
use App\Domain\Conversations\Adapters\SendResult;
use App\Domain\Conversations\Adapters\SendState;
use App\Domain\Conversations\Adapters\SplitsLongText;
use App\Domain\Conversations\Adapters\SupportsDelete;
use App\Domain\Conversations\Adapters\SupportsEdit;
use App\Domain\Conversations\Outbound\MessagePayload;
use App\Domain\Conversations\Storage\MessageRepository;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageRevision;
use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Events\EventPublisher;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * FR-21/FR-22/FR-23 + BR-03: edits and deletes NEVER rewrite history — the
 * prior content moves into message_revisions (append-only by grant: the app
 * role cannot UPDATE or DELETE revision rows), the row gets edited_at or the
 * deleted_at tombstone, and betting-dispute truth survives per retention.
 * Exposure of the preserved content is HistoryReader's, gated
 * conversations.history.full with the access itself audited (AC-06).
 *
 * Customer side (channel-originated): the inbound pipeline detects an edit by
 * external_message_id match — the frozen FR-08 contract carries no edit flag,
 * and does not need one: a normalized inbound whose external id already exists
 * IS the edit (the messages migration recorded this). Deletes have no fake-
 * channel raw shape; Doc 05 maps Telegram's reality onto customerDeleted().
 *
 * Staff side: {@see RevisionRules} says who may change what and how long — capability, the
 * seeded `telegram.message.delete` permission, and FR-23, which is absolute: AI messages are
 * never edited post-send, corrections are new messages (Doc 09's honesty rule).
 */
final class MessageEditing
{
    public function __construct(
        private readonly EventPublisher $events,
        private readonly AuditLogger $audit,
        private readonly AdapterRegistry $registry,
        private readonly RevisionRules $rules,
    ) {}

    /**
     * FR-21: a channel-originated edit — revision + new body, original kept.
     *
     * @param  int|null  $editDate  when the channel says this text was written (0 = the original);
     *                              null = the channel does not say. Inbound steps are tried again
     *                              after a pause, so an older text can arrive after a newer one: it
     *                              must not come back.
     */
    public function customerEdited(Message $message, ?string $newBody, ?int $editDate = null): Message
    {
        if ($editDate !== null) {
            return DB::transaction(function () use ($message, $newBody, $editDate): Message {
                /** @var Message $current */
                $current = Message::query()->whereKey($message->identifier())->lockForUpdate()->firstOrFail();
                $applied = $current->channel_meta['edit_date'] ?? null;
                if ($editDate < (is_int($applied) ? $applied : 0)) {
                    return $this->keepLateText($current, $newBody);
                }
                if ($editDate > 0 && $editDate !== $applied) {
                    DB::update(
                        "UPDATE messages SET channel_meta = channel_meta || jsonb_build_object('edit_date', ?::bigint) WHERE id = ?",
                        [$editDate, $current->identifier()],
                    );
                }

                return $this->customerEdited($current, $newBody);
            });
        }

        // C-09/NFR-04: an "edit" that changes nothing is a REDELIVERY, not an
        // edit. At-least-once is assumed everywhere, so a normalizer that
        // committed its row and died before ACKing gets replayed — and without
        // this guard that replay wrote a revision, stamped edited_at, emitted
        // message.edited and an audit entry, i.e. exactly the duplicated side
        // effects SS-04 forbids. Found by the step-9c node-kill drill: 78
        // spurious revisions across a 1k replay. Returning early keeps the
        // consumer idempotent at the domain layer, for every caller.
        if ($message->body === $newBody) {
            return $message;
        }

        return DB::transaction(function () use ($message, $newBody): Message {
            $this->writeRevision($message, 'edit', 'customer', null);

            Message::query()->whereKey($message->identifier())
                ->update(['body' => $newBody, 'edited_at' => DB::raw('now()')]);
            $message->refresh();

            $this->emit($message, 'message.edited', 'conversation.message_edited', AuditActor::Customer, null);

            return $message;
        });
    }

    /**
     * BR-03: a text that a newer edit has overtaken is not shown, but it is kept: betting disputes
     * need every version. A redelivery finds it already kept (C-09). The caller holds the row lock.
     */
    private function keepLateText(Message $current, ?string $lateBody): Message
    {
        if ($lateBody === $current->body || MessageRevision::query()
            ->where('message_id', $current->identifier())
            ->whereRaw('prior_body IS NOT DISTINCT FROM ?::text', [$lateBody])
            ->exists()) {
            return $current;
        }

        $this->writeRevision((clone $current)->forceFill(['body' => $lateBody]), 'edit', 'customer', null);
        Message::query()->whereKey($current->identifier())->update(['edited_at' => DB::raw('COALESCE(edited_at, now())')]);
        $current->refresh();
        $this->emit($current, 'message.edited', 'conversation.message_edited', AuditActor::Customer, null);

        return $current;
    }

    /** FR-21: "deleted by customer" — a tombstone the staff still sees. */
    public function customerDeleted(Message $message): Message
    {
        return DB::transaction(function () use ($message): Message {
            $this->writeRevision($message, 'delete', 'customer', null);

            Message::query()->whereKey($message->identifier())
                ->update(['deleted_at' => DB::raw('now()')]);
            $message->refresh();

            $this->emit($message, 'message.deleted', 'conversation.message_deleted', AuditActor::Customer, null);

            return $message;
        });
    }

    /**
     * FR-22/FR-23: staff-side outbound edit. RevisionRules decides who, what and how long; the channel has the
     * last word. The row changes only when the channel said yes: what an agent reads is what the customer has.
     *
     * @throws RevisionRefused
     */
    public function staffEdit(Message $message, User $actor, string $newBody): Message
    {
        return $this->byStaff($message, $actor, 'edit', function (Message $current, Conversation $conversation) use ($actor, $newBody): void {
            if ($current->body === $newBody) {
                return; // C-09: the same edit twice is one edit
            }

            $adapter = $this->registry->adapter($conversation->channel);
            $payload = MessagePayload::of((clone $current)->forceFill(['body' => $newBody]));
            if (! $adapter instanceof SupportsEdit || $payload === null) {
                throw new RevisionRefused(RevisionRefused::CHANNEL_CANNOT);
            }
            if (! $this->fits($adapter, $payload)) {
                throw new RevisionRefused(RevisionRefused::TOO_LONG);
            }

            $this->writeRevision($current, 'edit', 'staff', $actor->identifier());
            Message::query()->whereKey($current->identifier())->update(['body' => $newBody, 'edited_at' => DB::raw('now()')]);
            $this->emit($current, 'message.edited', 'conversation.message_edited', AuditActor::Staff, $actor->identifier());

            $this->mustWork($adapter->editMessage(
                $conversation->external_chat_id,
                (string) $current->external_message_id,
                $payload,
                ChannelContext::for($conversation),
            ));
        });
    }

    /**
     * FR-22: staff-side delete, for the customer too — capability AND telegram.message.delete gated.
     *
     * @throws RevisionRefused
     */
    public function staffDelete(Message $message, User $actor): Message
    {
        return $this->byStaff($message, $actor, 'delete', function (Message $current, Conversation $conversation) use ($actor): void {
            $adapter = $this->registry->adapter($conversation->channel);
            if (! $adapter instanceof SupportsDelete) {
                throw new RevisionRefused(RevisionRefused::CHANNEL_CANNOT);
            }

            $this->writeRevision($current, 'delete', 'staff', $actor->identifier());
            Message::query()->whereKey($current->identifier())->update(['deleted_at' => DB::raw('now()')]);
            $this->emit($current, 'message.deleted', 'conversation.message_deleted', AuditActor::Staff, $actor->identifier());

            $this->mustWork($adapter->deleteMessage(
                $conversation->external_chat_id,
                (string) $current->external_message_id,
                ChannelContext::for($conversation),
            ));
        });
    }

    /**
     * One change of one message at a time, all of it or nothing: the row is locked, the channel is asked last,
     * and its "no" takes back what was written here.
     *
     * @param  'edit'|'delete'  $what
     * @param  Closure(Message, Conversation): void  $change
     */
    private function byStaff(Message $message, User $actor, string $what, Closure $change): Message
    {
        return DB::transaction(function () use ($message, $actor, $what, $change): Message {
            $current = Message::query()->whereKey($message->identifier())->lockForUpdate()->firstOrFail();
            $conversation = Conversation::query()->findOrFail($current->conversation_id);

            if ($what === 'delete' && $current->deleted_at !== null) {
                return $message->refresh(); // C-09: gone already
            }
            $rule = $this->rules->of($conversation, $actor, [$current->identifier()])[$current->identifier()] ?? throw new RevisionRefused(RevisionRefused::CHANNEL_CANNOT);
            $refused = $rule[$what];
            if ($refused !== null) {
                throw new RevisionRefused($refused);
            }
            if ($current->external_message_id === null) {
                throw new RevisionRefused(RevisionRefused::NOT_SENT); // the channel gave it no number to name it by
            }

            $change($current, $conversation);

            return $message->refresh();
        });
    }

    private function fits(ChannelAdapter $adapter, DeliverablePayload $payload): bool
    {
        $body = (string) $payload->body;

        return strlen($body) <= MessageRepository::MAX_BODY_BYTES && match (true) {
            $payload->media !== [] && $adapter instanceof CarriesFiles => $adapter->captionFits($body),
            $payload->media === [] && $adapter instanceof SplitsLongText => count($adapter->splitText($body, 'en')) === 1,
            default => mb_strlen($body) <= $adapter->capabilities()->maxText,
        };
    }

    private function mustWork(SendResult $result): void
    {
        if ($result->state === SendState::Sent) {
            return;
        }

        throw new RevisionRefused(match ($result->error?->reason) {
            DeliveryFailureReason::NetworkError, DeliveryFailureReason::ChannelUnavailable, DeliveryFailureReason::DeliveryUnknown,
            DeliveryFailureReason::RateLimited, DeliveryFailureReason::CredentialsUnavailable => RevisionRefused::NO_ANSWER,
            default => RevisionRefused::CHANNEL_REFUSED,
        });
    }

    private function writeRevision(Message $message, string $kind, string $source, ?string $actorId): void
    {
        MessageRevision::query()->create([
            'id' => (string) Str::uuid7(),
            'message_id' => $message->identifier(),
            'message_created_at' => $message->getAttribute('created_at'),
            'conversation_id' => $message->conversation_id,
            'revision_kind' => $kind,
            'source' => $source,
            'actor_id' => $actorId,
            'prior_body' => $message->body,
            'prior_media' => json_encode($message->media, JSON_THROW_ON_ERROR),
        ]);
    }

    private function emit(Message $message, string $event, string $auditAction, AuditActor $actor, ?string $actorId): void
    {
        $this->events->publish($event, [
            'tenant_id' => $message->getAttribute('tenant_id'),
            'message_id' => $message->identifier(),
            'conversation_id' => $message->conversation_id,
        ]);

        $this->audit->record(
            actionKey: $auditAction,
            entity: 'message',
            entityId: $message->identifier(),
            actorType: $actor,
            actorId: $actorId,
            payload: [
                'conversation_id' => $message->conversation_id,
                'message_id' => $message->identifier(),
            ],
        );
    }
}
