<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Inbound;

use App\Domain\Conversations\Actions\ConversationBlocking;
use App\Domain\Conversations\Adapters\NormalizedInbound;
use App\Domain\Conversations\Storage\ConversationRepository;
use App\Domain\Conversations\Storage\MessageRepository;
use App\Domain\Customers\Blocking\CascadeMemory;
use App\Domain\Customers\Identity\ChannelIdentityMap;
use App\Models\Conversation;
use App\Models\Message;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Events\EventPublisher;
use Illuminate\Support\Facades\DB;

/**
 * FR-10 step 4: persist the message in ONE transaction with its outbox event.
 *
 * One transaction is the zero-loss contract (NFR-04, Doc 01 C-06): a message row
 * without its `message.received` event is invisible to every subscriber forever; an
 * event without its row is a lie. Neither can exist alone, so they commit together
 * or not at all — and the fan-out (AI turn decision, ticket routing, realtime,
 * unread counters) consumes the EVENT as subscribers, never as pipeline steps
 * (FR-10 step 6). The subscriber wiring lands with its owners: Doc 09 (AI), Doc 06
 * (routing), step 8 (realtime + the unread-counter rollup consumer).
 *
 * FR-11 is the one branch: inbound on a blocked conversation is STORED with
 * quarantined=true and gets NO fan-out except audit — no event, no batch-tail
 * hint, nothing a subscriber will ever see. Unblocking does not retro-fan-out:
 * nothing replays quarantined rows onto the bus, by construction — there is no
 * code path that publishes an event for an already-persisted quarantined message,
 * and the FR-11 test pins that absence. (Doc 06's spam disposition READS the
 * quarantined flag; it does not receive events for it.)
 *
 * Recency rollups (last_customer_message_at) are stamped for quarantined rows too:
 * they are storage truth, not fan-out — Doc 06's disposition view needs to see
 * WHEN the quarantined traffic arrived.
 */
final class InboundPersister
{
    /** A deadlock (40P01) is tried again, three times in all; after that the job of the message has its own tries. */
    private const TRIES = 3;

    /** How many merges are followed at most. */
    private const MERGES = 10;

    public function __construct(
        private readonly ConversationRepository $conversations,
        private readonly MessageRepository $messages,
        private readonly EventPublisher $events,
        private readonly AuditLogger $audit,
        private readonly CustomerMessageHooks $customerMessageHooks,
        private readonly ConnectionLines $lines,
        private readonly ConversationBlocking $blocking,
    ) {}

    /** FR-21: the message this inbound edits — looked for in its own conversation only. */
    public function edits(string $channel, string $channelRefId, NormalizedInbound $inbound): ?Message
    {
        $conversation = $this->conversations->find($channel, $channelRefId, $inbound->externalChatId);

        if ($conversation === null) {
            return null;
        }
        if (! array_key_exists('connection_id', $inbound->channelMeta)) {
            return $this->messages->findByExternalMessageId($conversation, $inbound->externalMessageId);
        }
        $line = $inbound->channelMeta['connection_id'];

        return $this->messages->findByExternalMessageId($conversation, $inbound->externalMessageId,
            is_string($line) ? $this->lines->sameLine($channel, $channelRefId, $line) : [null]);
    }

    /**
     * @param  bool  $once  a message whose number the chat already has is returned as it is
     *                      (wasRecentlyCreated is false then), and nothing is written
     */
    public function persist(
        string $channel,
        string $channelRefId,
        NormalizedInbound $inbound,
        string $customerId,
        ?InboundAuthor $author = null,
        bool $once = false,
    ): Message {
        return DB::transaction(function () use ($channel, $channelRefId, $inbound, $customerId, $author, $once): Message {
            $conversation = $this->conversations->findOrCreateForInbound(
                $channel,
                $channelRefId,
                $inbound->externalChatId,
                function () use ($channel, $inbound, &$customerId): string {
                    return $customerId = $this->liveProfile($customerId, $channel, $inbound->customer()->externalUserId);
                },
            );

            if ($conversation->wasRecentlyCreated) {
                $this->events->publish('conversation.created', [
                    'tenant_id' => $conversation->getAttribute('tenant_id'),
                    'conversation_id' => $conversation->identifier(),
                    'customer_id' => $customerId,
                    'channel' => $channel,
                ]);
                $this->blockedWithItsCustomer($conversation, $customerId);
            }

            // The chat is ours from here on, and read again after the wait: the message and its events
            // name the profile that has the chat now, and a block that came in the meantime counts.
            $this->conversations->touchCustomerActivity($conversation);
            // FR-21: the edit of this message, or the message of this edit, may have been saved while we waited.
            $saved = $once && ! $conversation->wasRecentlyCreated ? $this->edits($channel, $channelRefId, $inbound) : null;
            if ($saved !== null) {
                return $saved;
            }
            $owner = $conversation->getAttribute('customer_id');
            $customerId = is_string($owner) ? $owner : $customerId;

            // Doc 05 FR-11: only an adapter that REPORTS a connection line moves the
            // column — the key's presence decides, never the channel's name (N-20).
            // Before message.received, so its consumers read the current value.
            if (array_key_exists('connection_id', $inbound->channelMeta)) {
                $connectionId = $inbound->channelMeta['connection_id'];
                $this->conversations->recordBusinessConnection(
                    $conversation,
                    is_string($connectionId) && $connectionId !== '' ? $connectionId : null,
                );
            }

            $quarantined = $conversation->state === 'blocked';

            $message = $this->messages->persistInbound($conversation, $inbound, $customerId, $quarantined, $author);

            if ($quarantined) {
                $this->audit->record(
                    actionKey: 'conversation.message_quarantined',
                    entity: 'message',
                    entityId: $message->identifier(),
                    actorType: AuditActor::Customer,
                    actorId: $customerId,
                    payload: [
                        'conversation_id' => $conversation->identifier(),
                        'message_id' => $message->identifier(),
                    ],
                );

                return $message;
            }

            // The conversation row is locked (touchCustomerActivity), and the event is not out yet:
            // its consumers read what the channel's hook wrote.
            if ($author === null) {
                $this->customerMessageHooks->run($channel, $conversation, $inbound);
            }

            $this->events->publish('message.received', [
                'tenant_id' => $conversation->getAttribute('tenant_id'),
                'message_id' => $message->identifier(),
                'conversation_id' => $conversation->identifier(),
                'customer_id' => $customerId,
                'kind' => $inbound->kind->value,
            ]);

            return $message;
        }, self::TRIES);
    }

    /**
     * Doc 08 FR-18: a block holds on every channel, so also in a chat that begins after it. The profile's row is held
     * since liveProfile: a block or an unblock of this moment comes after us and finds the chat, and its marker.
     */
    private function blockedWithItsCustomer(Conversation $conversation, string $customerId): void
    {
        /** @var object{blocked: bool, blocked_reason: ?string}|null $customer */
        $customer = DB::table('customers')->where('id', $customerId)->first(['blocked', 'blocked_reason']);
        if ($customer === null || ! $customer->blocked) {
            return;
        }
        $tenantId = $conversation->getAttribute('tenant_id');
        CascadeMemory::remember(is_string($tenantId) ? $tenantId : '', $customerId, $conversation->identifier());
        $this->blocking->block($conversation, null, __('customers.block.cascade_reason', ['reason' => $customer->blocked_reason ?? '']));
    }

    /**
     * A new chat goes to the profile that has the sender's account now: the one that was looked up, the one it
     * was merged into since, or the one an unlink or an undo gave the account to. The order of the locks is the
     * one of CustomerMerge: the profile first, then the chat. FOR SHARE waits for a merge, an undo or an unlink
     * of this profile and lets other messages pass; each step reads the rows as they are after the wait. A
     * broken chain ends at the last profile reached: a message is never refused.
     */
    private function liveProfile(string $customerId, string $channel, string $externalUserId): string
    {
        $seen = [];
        $owner = $customerId;
        while (! isset($seen[$customerId]) && count($seen) < self::MERGES) {
            $seen[$customerId] = true;
            $mergedInto = DB::table('customers')->where('id', $customerId)->sharedLock()->value('merged_into_id');
            $ownerNow = DB::table('customer_identities')
                ->where('type', ChannelIdentityMap::typeFor($channel))->where('value', $externalUserId)->value('customer_id');
            if (is_string($ownerNow) && $ownerNow !== $owner) {
                $customerId = $owner = $ownerNow;
            } elseif (is_string($mergedInto)) {
                $customerId = $mergedInto;
            }
        }

        return $customerId;
    }
}
