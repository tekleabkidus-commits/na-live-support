<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Outbound;

use App\Domain\Conversations\Adapters\AdapterRegistry;
use App\Domain\Conversations\Adapters\SplitsLongText;
use App\Domain\Conversations\Messages\LanguageDetector;
use App\Domain\Conversations\Storage\MessageRepository;
use App\Jobs\Conversations\EnqueueOutboundLane;
use App\Models\Conversation;
use App\Models\Message;
use App\Support\Events\EventPublisher;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * FR-12: every compose source — agent (Doc 07), AI (Doc 09), automation
 * (Doc 12), system — enters HERE and only here: one transaction writes the row
 * in `queued` plus its `message.queued` outbox event, and the lane push rides an
 * afterCommit job on the channel's outbound family (C-06: the queue leg never
 * outruns the commit).
 *
 * T-03's outbound half: a caller-supplied idempotency key finds the ORIGINAL row
 * on retry — an offline composer reconciling (§9) or a double-clicked send never
 * writes a sibling. Uniqueness is a transaction-level advisory lock on tenant +
 * conversation + key, taken around the lookup AND the insert, plus the compose path's
 * single door — not a DB unique (the messages migration records why a partitioned
 * unique cannot span retries across a month boundary). Two requests with one key at
 * the same moment therefore write one row: the second waits, then finds the first.
 * A caller that is inside its own transaction holds the lock until that one ends.
 *
 * BR-02's early half: composing INTO a blocked conversation refuses immediately
 * with `conversation_blocked` — automations included, no exceptions. (EC-04 —
 * blocked BETWEEN compose and send — is the lane worker's check.)
 *
 * A TEXT LONGER THAN THE CHANNEL TAKES (Doc 05 FR-16, ADR 0025) becomes several rows,
 * written in one transaction and pushed onto the lane together: part 1 carries the
 * caller's idempotency key and is what compose() returns, so a repeated compose still
 * finds the original and writes no second set.
 *
 * kind=note never composes here: notes are not deliverable (SEC-07's type-level
 * exclusion — DeliverablePayload has no note constructor) and take the notes
 * path (step 6). The guard below just makes the refusal loud and named.
 */
final class ComposeOutbound
{
    public function __construct(
        private readonly MessageRepository $messages,
        private readonly EventPublisher $events,
        private readonly AdapterRegistry $registry,
        private readonly \App\Domain\Customers\Blocking\CustomerSendGuard $customerGuard,
    ) {}

    /**
     * @param  array<string, mixed>  $channelMeta  COUNTERSIGNED CORE EDIT (S09 step 10 packet): passthrough to persistOutbound, nothing else
     */
    public function compose(
        Conversation $conversation,
        string $authorType,
        ?string $authorId,
        string $kind,
        ?string $body,
        ?string $idempotencyKey = null,
        array $channelMeta = [],
    ): Message {
        return $this->composeOnce($conversation, $authorType, $authorId, $kind, $body, $idempotencyKey, $channelMeta)->message;
    }

    /**
     * compose(), and whether THIS call created the message: a repeat under a known key
     * answers the original with created=false and writes, publishes and pushes nothing.
     *
     * @param  array<string, mixed>  $channelMeta
     */
    public function composeOnce(
        Conversation $conversation,
        string $authorType,
        ?string $authorId,
        string $kind,
        ?string $body,
        ?string $idempotencyKey = null,
        array $channelMeta = [],
    ): ComposeResult {
        if ($kind === 'note') {
            throw new DomainException('notes are not deliverable and never compose as outbound (SEC-07/BR-01) — use the notes path.');
        }

        if ($conversation->state === 'blocked') {
            throw new DomainException('conversation_blocked: no outbound to a blocked conversation, no exceptions (BR-02).');
        }

        // RULED CORE EDIT (S08 escalation #2, plan-forecast accepted at the
        // plan audit, landing ordered at the step-6 acceptance): Doc 08
        // T-06's SECOND BELT — the customer-level guard, checked on every
        // outbound so a conversation created MID-CASCADE is still refused and
        // a crashed cascade cannot open a gap (FS-04). Sabotage #8 removes
        // this call and AC-06's mid-cascade clause goes red.
        if ($this->customerGuard->refuses($conversation->customer_id)) {
            throw new DomainException('customer_blocked: this customer is blocked on every channel — nothing can be sent (Doc 08 FR-18/T-06).');
        }

        // COUNTERSIGNED CORE EDIT (S12 PACKET P-SEND, batch-C checkpoint):
        // Doc 12 T-06's staff half — "unresolved detection blocks at the send
        // API, not only UI". A deliverable body carrying an unresolved
        // {{variable}} pill refuses with the stable code (C-04); notes never
        // reach here (the guard above), so a DRAFT may hold pills — a SEND
        // may not. The automation half is SendMacroReplyAction's.
        if ($body !== null && \App\Domain\Macros\MacroGuard::unresolvedIn($body) !== []) {
            throw new DomainException('blank_variable: the body carries unresolved variable pills — resolve or remove them before sending (Doc 12 T-06/BR-04).');
        }

        $parts = DB::transaction(function () use ($conversation, $authorType, $authorId, $kind, $body, $idempotencyKey, $channelMeta): array|Message {
            if ($idempotencyKey !== null) {
                // T-03: lock, THEN look, THEN write — one session at a time per key.
                $this->messages->lockIdempotencyKey($conversation, $idempotencyKey);
                $original = $this->messages->findByIdempotencyKey($conversation, $idempotencyKey);

                if ($original instanceof Message) {
                    return $original; // the retry finds the original, never a sibling
                }
            }

            $texts = $this->texts($conversation, $kind, $body);
            foreach ($texts as $text) {
                // The table counts BYTES (messages_body_size_check). Said here, as a refusal
                // the caller can answer — never a failed insert it would take for a server error.
                if ($text !== null && strlen($text) > MessageRepository::MAX_BODY_BYTES) {
                    throw new BodyTooLong('body_too_long: one message holds at most '.MessageRepository::MAX_BODY_BYTES.' bytes.');
                }
            }
            $total = count($texts);
            $splitId = $total > 1 ? (string) Str::uuid7() : null;
            $parts = [];

            foreach ($texts as $i => $text) {
                $part = $this->messages->persistOutbound(
                    $conversation, $authorType, $authorId, $kind, $text,
                    // Each part is its own send, so each needs its own key at the channel.
                    $i === 0 || $idempotencyKey === null ? $idempotencyKey : hash('sha256', $idempotencyKey.'#'.($i + 1)),
                    ($i === 0 ? $channelMeta : []) + ($splitId === null ? [] : ['split' => ['id' => $splitId, 'index' => $i + 1, 'total' => $total]]),
                );

                $this->events->publish('message.queued', [
                    'tenant_id' => $conversation->getAttribute('tenant_id'),
                    'message_id' => $part->identifier(),
                    'conversation_id' => $conversation->identifier(),
                ]);

                $parts[] = $part;
            }

            return $parts;
        });

        if ($parts instanceof Message) {
            return new ComposeResult($parts, false);
        }

        $message = array_shift($parts);

        // afterCommit by bus default (C-06): the lane learns of the row only
        // after the row exists for every reader.
        EnqueueOutboundLane::dispatch(
            $conversation->identifier(),
            $message->identifier(),
            array_map(static fn (Message $part): string => $part->identifier(), $parts),
        )
            ->onQueue($this->registry->outboundFamily($conversation->channel));

        return new ComposeResult($message, true);
    }

    /**
     * A repeat found its row still QUEUED: its lane push may never have happened (the
     * queue was down right after the commit, and the caller was told "server error").
     * Push it again, with the later parts of a split text that still wait behind it.
     * A second lane entry for the same row is safe — the worker sends a row once
     * (EnqueueOutboundLane's own contract). A row that left the queue is not pushed.
     */
    public function pushAgain(Conversation $conversation, Message $stored): bool
    {
        if ($stored->delivery_state !== DeliveryState::Queued->value) {
            return false;
        }

        $position = $stored->splitPosition()['index'] ?? 0;
        $later = [];
        foreach ($this->messages->splitParts($stored) as $part) {
            if (($part->splitPosition()['index'] ?? 0) > $position && $part->delivery_state === DeliveryState::Queued->value) {
                $later[] = $part->identifier();
            }
        }

        EnqueueOutboundLane::dispatch($conversation->identifier(), $stored->identifier(), $later)
            ->onQueue($this->registry->outboundFamily($conversation->channel));

        return true;
    }

    /**
     * Is `$body` the text this stored send carries? A key belongs to one exact text, so a
     * door that sees a known key with another text must not answer "sent". Exact for a
     * long text that left as several parts. A part that was edited or deleted since no
     * longer holds the original text: then the question cannot be answered, and is not asked.
     */
    public function carriesText(Conversation $conversation, Message $stored, string $body): bool
    {
        $parts = $this->messages->splitParts($stored);

        foreach ($parts as $part) {
            if ($part->getAttribute('edited_at') !== null || $part->getAttribute('deleted_at') !== null) {
                return true;
            }
        }

        return array_map(static fn (Message $part): ?string => $part->body, $parts)
            === $this->texts($conversation, (string) $stored->kind, $body);
    }

    /**
     * The body as the message(s) this channel can carry — one, unless the adapter splits.
     *
     * @return non-empty-list<string|null>
     */
    private function texts(Conversation $conversation, string $kind, ?string $body): array
    {
        $adapter = $this->registry->adapter($conversation->channel);

        if ($kind !== 'text' || $body === null || ! $adapter instanceof SplitsLongText) {
            return [$body];
        }

        $parts = $adapter->splitText($body, app(LanguageDetector::class)->detect($body) ?? 'en');

        return $parts === [] ? [$body] : $parts;
    }
}
