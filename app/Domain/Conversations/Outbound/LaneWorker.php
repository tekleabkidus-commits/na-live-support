<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Outbound;

use App\Domain\Ai\KillSwitch\WaitingAnswers;
use App\Domain\Conversations\Adapters\AdapterRegistry;
use App\Domain\Conversations\Adapters\ChannelContext;
use App\Domain\Conversations\Adapters\DeliverablePayload;
use App\Domain\Conversations\Adapters\OutboundMessage;
use App\Domain\Conversations\Adapters\SendState;
use App\Domain\Conversations\Storage\MessageRepository;
use App\Domain\Customers\Blocking\CustomerSendGuard;
use App\Models\Conversation;
use App\Models\Message;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Events\EventPublisher;
use Carbon\CarbonImmutable;
use Closure;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * FR-15's lane consumer: one attempt per lane per cycle, round-robin — the §12
 * fairness rule is this structure, not a scheduler (a hot conversation gets one
 * send per cycle exactly like an idle-then-active one; no lane can monopolize).
 *
 * Per head, in order:
 *  - a row already terminal (canceled/sent/…) is popped and skipped — the lane
 *    is a work queue, not truth;
 *  - EC-04: conversation blocked between compose and send → canceled, with
 *    reason `conversation_blocked`;
 *  - a failed_retryable head inside its backoff window BLOCKS the lane
 *    (out-of-order prevention) until the 10-min cap, then lane-skip: the head
 *    demotes to the tail, `conversation.lane_skipped` fires (A-4's name) with
 *    its audit entry, once per reply, and the lane drains past it. The last wait of
 *    FR-13 (10 min) ends after the cap, so the skipped reply still has one retry left;
 *  - FS-01: when the channel comes back, that waiting ends and the lane goes on in order;
 *  - FR-16: the rate gate refusing means the head WAITS in queued — not an
 *    error, not a drop, just "not this cycle";
 *  - a part of a split text never overtakes an earlier part (Doc 05 EC-09): while one
 *    before it is unsent, THAT part is this lane's business — see earlierUnsentPart();
 *  - otherwise: queued/failed_retryable → sending → adapter.send → sent, or
 *    failed_retryable with the FR-13 backoff schedule stamped (the channel's own waiting
 *    time first, Doc 05 FR-18), or failed_final
 *    (non-retryable class, or all five retries used).
 *
 * `$now` is always a parameter (§8 no-clock rule) — the lanes:work loop passes
 * wall time; every test passes a derived instant.
 *
 * Step-4 scope: text payloads. Outbound MEDIA payloads arrive with step 5's
 * media chain (OutboundMedia exists; nothing composes it yet).
 */
final class LaneWorker
{
    /** FR-15: a blocked lane head holds the lane at most this long. */
    public const HEAD_BLOCK_CAP_SECONDS = 600;

    /** In delivery_error: this reply held its lane for the whole cap once, and that was announced. */
    private const SKIPPED_AT = 'lane_skipped_at';

    /** In delivery_error, only when the channel was away: how often it had come back by then. */
    private const RECOVERIES_SEEN = 'channel_recoveries';

    /** In delivery_error: this reply was tried once because the channel came back. */
    private const WOKEN_AT = 'woken_at';

    /** What a reply remembers of the outage, from one try to the next. */
    public const MEMORY = [self::SKIPPED_AT => true, self::WOKEN_AT => true, self::RECOVERIES_SEEN => true];

    public function __construct(
        private readonly OutboundLanes $lanes,
        private readonly MessageRepository $messages,
        private readonly DeliveryStateMachine $machine,
        private readonly RateGate $rateGate,
        private readonly AdapterRegistry $registry,
        private readonly EventPublisher $events,
        private readonly AuditLogger $audit,
        private readonly ChannelHealthTracker $health,
        private readonly CustomerSendGuard $customerGuard,
        private readonly WaitingAnswers $answers,
    ) {}

    /**
     * One round-robin cycle over every active lane. Returns attempted sends.
     *
     * @param  (Closure(): bool)|null  $beforeEachLane  `lanes:work` looks here whether it still is the
     *                                                  only worker of its tenant; it throws when not.
     *                                                  False: it is asked to stop, and the round ends
     *                                                  before the next chat
     * @param  (Closure(): CarbonImmutable)|null  $clock  the time of an answer: a round can take long, and a wait
     *                                                    counts from the answer. Without it `$now` is that time.
     */
    public function processOnce(CarbonImmutable $now, ?Closure $beforeEachLane = null, ?Closure $clock = null): int
    {
        $attempts = 0;

        foreach ($this->lanes->activeLanes() as $conversationId) {
            if ($beforeEachLane !== null && ! $beforeEachLane()) {
                break;
            }
            $attempts += $this->processLane($conversationId, $now, $clock ?? static fn (): CarbonImmutable => $now) ? 1 : 0;
        }

        return $attempts;
    }

    /** @param Closure(): CarbonImmutable $clock */
    private function processLane(string $conversationId, CarbonImmutable $now, Closure $clock): bool
    {
        $before = null; // the time of the next try, when it is tried before that
        $headId = $this->lanes->peekHead($conversationId);

        if ($headId === null) {
            return false;
        }

        $message = $this->messages->findById($headId);

        if (! $message instanceof Message) {
            // A lane entry with no row: the compose transaction rolled back after
            // the push raced in — impossible via ComposeOutbound (afterCommit),
            // but the lane never trusts itself over Postgres.
            $this->lanes->remove($conversationId, $headId);

            return false;
        }

        $state = (string) $message->delivery_state;

        if (in_array($state, ['sent', 'delivered', 'failed_final', 'canceled'], true)) {
            $this->lanes->remove($conversationId, $headId);

            return false;
        }

        $conversation = Conversation::query()->find($message->conversation_id);

        if (! $conversation instanceof Conversation) {
            throw new DomainException('lane head references a conversation this tenant cannot see — investigate RLS context.');
        }

        if ($state === 'sending') {
            // A head stuck in `sending` is a worker that died mid-send. Re-sending
            // blind risks a double delivery; SendingReconciler, which `lanes:work` runs,
            // decides (SS-04, ADR 0025). Until then the lane holds — out-of-order
            // prevention outranks throughput (FR-15). Also for a customer who is blocked
            // since: the reply may have arrived, and its failure must say so.
            return false;
        }

        // EC-04/BR-02: blocked between compose and send. A pristine queued row
        // cancels (FR-13: canceled is pre-send only); a mid-retry row has already
        // been send-attempted, so its legal exit is failed_final — same reason.
        // The customer-level guard as well (Doc 08 T-06's second belt, the one the compose
        // door asks): a reply that waited here while the customer was blocked does not go.
        if ($conversation->state === 'blocked' || $this->customerGuard->refuses((string) $conversation->customer_id)) {
            $this->machine->transition(
                $message,
                $state === 'queued' ? DeliveryState::Canceled : DeliveryState::FailedFinal,
                reason: 'conversation_blocked',
            );
            $this->lanes->remove($conversationId, $headId);

            return false;
        }

        $earlier = $this->earlierUnsentPart($message);

        if ($earlier instanceof Message) {
            if (in_array($earlier->delivery_state, ['failed_final', 'canceled'], true)) {
                return $this->waitBehind($conversationId, $earlier, $message, $now);
            }

            // It went back to `queued` on a manual retry, or it was moved to the tail while
            // retrying: sending resumes there. The lane entry in front stays where it is.
            $message = $earlier;
            $state = (string) $earlier->delivery_state;
        }

        $isHead = $message->identifier() === $headId;

        if ($state === 'sending') {
            return false; // the earlier part: the same as for the head above
        }

        // Doc 09 AC-08: a generated answer that waited here while the chatbot was switched off does
        // not go. Asked in every cycle, so also between two tries, and right before the send.
        // HandOverStoppedAnswer then takes the customer to a person.
        if ($this->answers->stops($message, $conversation)) {
            $this->machine->transition(
                $message,
                $state === 'queued' ? DeliveryState::Canceled : DeliveryState::FailedFinal,
                ['reason' => WaitingAnswers::STOPPED] + ($message->delivery_error ?? []),
                WaitingAnswers::STOPPED,
            );
            $this->takeOutIf($isHead, $conversationId, $message);

            return false;
        }

        if ($state === 'failed_retryable') {
            $error = $message->delivery_error ?? [];
            $nextRaw = $error['next_attempt_at'] ?? null;
            $firstRaw = $error['first_failed_at'] ?? null;
            $nextAttemptAt = is_string($nextRaw) ? CarbonImmutable::parse($nextRaw) : $now;
            $firstFailedAt = is_string($firstRaw) ? CarbonImmutable::parse($firstRaw) : $now;

            $before = $now->lessThan($nextAttemptAt) ? $nextAttemptAt : null;

            if ($before !== null && ! $this->channelCameBack($conversation, $error)) {
                if ($now->diffInSeconds($firstFailedAt, true) > self::HEAD_BLOCK_CAP_SECONDS) {
                    $this->laneSkip($conversation, $message, $headId, $now);
                }

                return false; // the head blocks the lane (out-of-order prevention)
            }
        }

        // FR-16: over-limit waits in queued — not this cycle, nothing changes.
        if (! $this->rateGate->allowSend($conversation->channel, $conversation->channel_ref_id, $now)) {
            return false;
        }

        $this->attemptSend($conversation, $message, $now, $isHead, $before, $clock);

        return true;
    }

    /**
     * FS-01, "automatic drain on recovery": this reply failed because the channel was away, and
     * the channel has come back since. It is tried now; the rate limits still pace it.
     *
     * Once per reply, and when that try fails the reply keeps its waits and its sends. When a
     * channel works for some chats only, it "comes back" every few seconds, and a reply would
     * otherwise use up FR-13's twelve minutes within one.
     *
     * @param  array<string, mixed>  $error
     */
    private function channelCameBack(Conversation $conversation, array $error): bool
    {
        $seen = $error[self::RECOVERIES_SEEN] ?? null;

        return is_int($seen) && ! isset($error[self::WOKEN_AT]) && $this->health->recoveries($conversation->channel, $conversation->channel_ref_id) > $seen;
    }

    /** @param Closure(): CarbonImmutable $clock */
    private function attemptSend(Conversation $conversation, Message $message, CarbonImmutable $now, bool $isHead, ?CarbonImmutable $before, Closure $clock): void
    {
        $priorError = $message->delivery_error ?? [];
        // Read before the send: when the channel comes back while this one is failing, that is news.
        // And before the row says "sending": when this read fails, the channel was not asked.
        $recoveries = $this->health->recoveries($conversation->channel, $conversation->channel_ref_id);

        $this->machine->transition($message, DeliveryState::Sending, $priorError === [] ? null : $priorError);

        $adapter = $this->registry->adapter($conversation->channel);

        $result = $adapter->send(new OutboundMessage(
            externalChatId: $conversation->external_chat_id,
            payload: DeliverablePayload::text((string) $message->body),
            channelMeta: ChannelContext::for($conversation, $now),
            idempotencyKey: $message->client_idempotency_key,
        ));

        $answeredAt = $clock();

        if ($result->state === SendState::Sent) {
            if (is_string($result->externalMessageId)) {
                $this->messages->recordExternalMessageId($message, $result->externalMessageId, $conversation);
            }

            $this->machine->transition($message, DeliveryState::Sent);
            $this->takeOutIf($isHead, $conversation->identifier(), $message);

            // FS-01: first success after a down transition announces recovery.
            $this->health->observeSuccess($conversation->channel, $conversation->channel_ref_id);

            return;
        }

        $error = $result->error;

        // FS-01: channel-class failures feed the health streak (transition-only
        // announcements; see ChannelHealthTracker for which classes count).
        $this->health->observeFailure($conversation->channel, $conversation->channel_ref_id, $error?->reason);
        $reason = $error?->reason->value ?? 'unknown';
        $priorAttempts = $priorError['attempts'] ?? 0;
        // Zero seconds: our own pacing refused and the channel was never asked. That is FR-16's
        // waiting, so it uses no attempt. A try before its time (FS-01) uses none either.
        $paced = $error?->retryAfterSeconds === 0;
        $attempts = (is_int($priorAttempts) ? $priorAttempts : 0) + ($paced || $before !== null ? 0 : 1);
        $kept = array_intersect_key($priorError, [self::SKIPPED_AT => true, self::WOKEN_AT => true] + ($paced ? [self::RECOVERIES_SEEN => true] : []))
            + ($before !== null && ! $paced ? [self::WOKEN_AT => $now->toIso8601String()] : []);

        // FR-14: non-retryable classes go final IMMEDIATELY with their reason code.
        if ($error === null || ! $error->retryable() || $attempts >= DeliveryStateMachine::MAX_SEND_ATTEMPTS) {
            $this->machine->transition($message, DeliveryState::FailedFinal, [
                'reason' => $reason,
                'attempts' => $attempts,
                'failed_at' => $now->toIso8601String(),
            ] + $kept, $reason);
            $this->takeOutIf($isHead, $conversation->identifier(), $message);

            return;
        }

        // The longer of FR-13's step and the time that the channel asks for (Doc 05 FR-18): a channel
        // that says "one second" again and again must not use up the retries within seconds.
        $asked = $error->retryAfterSeconds ?? 0;
        $nextAttemptAt = $before === null
            ? $answeredAt->addSeconds($paced ? 1 : max(DeliveryStateMachine::BACKOFF_SECONDS[$attempts - 1], $asked))
            // Tried before its time: it keeps that time, unless the channel asks for a longer wait.
            : $before->max($answeredAt->addSeconds($asked));

        $this->machine->transition($message, DeliveryState::FailedRetryable, [
            'reason' => $reason,
            'attempts' => $attempts,
            'first_failed_at' => is_string($priorError['first_failed_at'] ?? null)
                ? $priorError['first_failed_at']
                : $now->toIso8601String(),
            // With the fraction of the second: without it the wait would be up to a second too short.
            'next_attempt_at' => $nextAttemptAt->format('Y-m-d\TH:i:s.uP'),
        ] + $kept + (ChannelHealthTracker::saysTheChannelIsAway($error->reason)
            ? [self::RECOVERIES_SEEN => $recoveries]
            : []));
        // The head stays: that IS the lane block.
    }

    /** The first part of the same split text that comes before this one and has not been sent. */
    private function earlierUnsentPart(Message $message): ?Message
    {
        $position = $message->splitPosition();

        if ($position === null || $position['index'] === 1) {
            return null;
        }

        foreach ($this->messages->splitParts($message) as $part) {
            if (($part->splitPosition()['index'] ?? 0) >= $position['index']) {
                return null;
            }

            if (! in_array($part->delivery_state, ['sent', 'delivered'], true)) {
                return $part;
            }
        }

        return null;
    }

    /**
     * An earlier part will not be sent on its own. Canceled: the rest is canceled with it.
     * Failed: the lane holds, up to FR-15's cap, for somebody to press retry; after that the
     * later parts LEAVE the lane, still `queued`, so newer replies can go. RetryOutbound
     * brings them back. They never go out with a hole in the text.
     */
    private function waitBehind(string $conversationId, Message $earlier, Message $head, CarbonImmutable $now): bool
    {
        if ($earlier->delivery_state === DeliveryState::Canceled->value) {
            $this->machine->transition(
                $head,
                $head->delivery_state === DeliveryState::Queued->value ? DeliveryState::Canceled : DeliveryState::FailedFinal,
                reason: 'earlier_part_canceled',
            );
            $this->lanes->remove($conversationId, $head->identifier());

            return false;
        }

        if (($earlier->delivery_error['reason'] ?? null) === WaitingAnswers::STOPPED) {
            // Nobody has to press retry: the lane goes on at once, to the hand-over text behind it.
            $this->lanes->remove($conversationId, $head->identifier());

            return false;
        }

        $failedAt = $earlier->delivery_error['failed_at'] ?? null;
        $heldBefore = isset($earlier->delivery_error[self::SKIPPED_AT]);

        if (! $heldBefore && is_string($failedAt) && $now->diffInSeconds(CarbonImmutable::parse($failedAt), true) <= self::HEAD_BLOCK_CAP_SECONDS) {
            return false;
        }

        if (! $heldBefore && ($head->splitPosition()['index'] ?? 0) === ($earlier->splitPosition()['index'] ?? 0) + 1) {
            $this->announceLaneSkip($conversationId, $earlier);
        }
        $this->lanes->remove($conversationId, $head->identifier());

        return false;
    }

    /** The lane entry goes only when it is the row that was just decided. */
    private function takeOutIf(bool $isHead, string $conversationId, Message $message): void
    {
        if ($isHead) {
            $this->lanes->remove($conversationId, $message->identifier());
        }
    }

    /**
     * FR-15's cap: warn once, move the entry in front to the tail, drain the lane past it. That
     * entry is the stuck reply itself, or a later part of its split text. The reply waits
     * on for its last retry, so this is asked again every cycle: a newer reply must still get
     * past it, but the warning is given one time.
     */
    private function laneSkip(Conversation $conversation, Message $message, string $headId, CarbonImmutable $now): void
    {
        $conversationId = $conversation->identifier();
        $error = $message->delivery_error ?? [];

        if (! isset($error[self::SKIPPED_AT])) {
            DB::transaction(function () use ($conversationId, $message, $error, $now): void {
                $row = Message::query()->whereKey($message->identifier())->lockForUpdate()->first();

                if ($row?->delivery_error !== $error) {
                    return; // another worker told it, or has tried the reply since
                }

                $this->messages->moveDeliveryState(
                    $message,
                    DeliveryState::FailedRetryable->value,
                    DeliveryState::FailedRetryable->value,
                    $error + [self::SKIPPED_AT => $now->toIso8601String()],
                );
                $this->announceLaneSkip($conversationId, $message);
            });
        }

        if (count($this->lanes->entries($conversationId)) > 1) {
            $this->lanes->moveToTail($conversationId, $headId);
        }
    }

    private function announceLaneSkip(string $conversationId, Message $message): void
    {
        DB::transaction(function () use ($conversationId, $message): void {
            $this->events->publish('conversation.lane_skipped', [
                'tenant_id' => $message->getAttribute('tenant_id'),
                'conversation_id' => $conversationId,
                'message_id' => $message->identifier(),
            ]);

            $this->audit->record(
                actionKey: 'conversation.lane_skipped',
                entity: 'conversation',
                entityId: $conversationId,
                actorType: AuditActor::System,
                payload: ['conversation_id' => $conversationId, 'message_id' => $message->identifier()],
            );
        });
    }
}
