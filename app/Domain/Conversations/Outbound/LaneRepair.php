<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Outbound;

use App\Models\Message;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Puts a reply that is in NO lane back into its lane (Doc 04 FR-12/FR-15, T-02).
 *
 * A lane is a Redis list on the queue cache, and Postgres is the truth (OutboundLanes).
 * When the cache loses its data — a restart without a disk — a reply that waited there
 * is still `queued` (or `failed_retryable`) in Postgres and in no list: the worker walks
 * the lists, so it never meets the row again and the reply stays "Queued" for ever.
 *
 * WHAT GOES BACK: an outbound row in `queued` or `failed_retryable`, untouched for
 * WAIT_SECONDS, that is not in its conversation's lane. Oldest first, and each one into
 * its place in the lane (OutboundLanes::putInOrder), so a conversation's replies go out
 * in the order they were written (UUIDv7, C-11). A lane that still holds its rows but
 * lost its index entry gets the entry back.
 *
 * WHAT DOES NOT:
 *  - a `failed_retryable` row whose waiting time is not over, or that used up FR-13's
 *    attempts. The repair only re-links; the retry rules stay LaneWorker's. Putting it
 *    back early would change nothing there, but "back in the lane" must mean "due";
 *  - a later part of a split text behind a part that failed for good: the lane DROPPED
 *    it on purpose (LaneWorker::waitBehind) and RetryOutbound brings it back;
 *  - a row of a chat where the customer already got something NEWER — a later reply, or
 *    an answer the account owner typed on the phone: it would arrive out of order
 *    (FR-15), perhaps hours late. It is marked failed with the reason
 *    `overtaken`, so a person sees it and can send it again. A row that a person has sent
 *    again already does go back;
 *  - a row behind an older reply of the same chat that waits for its retry;
 *  - a row nobody touched for MAX_AGE_HOURS: a reply from last week is not sent to the
 *    customer out of nowhere. It stays `queued`; `ops:doctor` shows such replies only
 *    once its check "replies queued over 5 minutes" is in (a separate change).
 *
 * IT CANNOT SEND TWICE (T-03). It writes a message ID into a list; the only state it
 * changes is "failed" for an overtaken row; it never sends. LaneWorker decides every
 * send from the row's state, and a row that is `sent` is popped unsent. A second entry for one row is only a wasted cycle —
 * and there is none, because the repair runs inside `lanes:work`, the one process of a
 * tenant that pops (it holds the tenant's lane lock), and looks before it pushes.
 *
 * `$now` is given (§8: no clock in here).
 */
final class LaneRepair
{
    /**
     * How long a row must be untouched before it counts as lost. A job that waits longer than that (ADR 0054) adds a
     * second entry afterwards; the worker takes it out unsent.
     */
    public const WAIT_SECONDS = 120;

    public const MAX_AGE_HOURS = 24;

    /** Rows looked at in one run; the next run takes the next ones. */
    public const BATCH = 200;

    /** Rows looked at in one run at most (pages of BATCH); a run that stops here says so. */
    public const MAX_ROWS = 5000;

    /** The reason code of a reply that was not sent because a newer one had already gone. */
    public const OVERTAKEN = 'overtaken';

    public function __construct(
        private readonly OutboundLanes $lanes,
        private readonly \App\Domain\Conversations\Storage\MessageRepository $messages,
        private readonly DeliveryStateMachine $machine,
    ) {}

    /** @return int the number of replies put back */
    public function repair(CarbonImmutable $now): int
    {
        /** @var array<string, list<string>> $inLane conversation id → the ids its lane holds */
        $inLane = [];
        /** @var array<string, true> $waiting conversations with an older reply that waits for its retry */
        $waiting = [];
        /** @var array<string, true> $indexed */
        $indexed = [];
        $back = 0;
        $overtaken = 0;
        $seen = 0;
        $afterId = null;

        do {
            $candidates = Message::query()
                ->where('direction', 'out')
                ->whereIn('delivery_state', [DeliveryState::Queued->value, DeliveryState::FailedRetryable->value])
                // Partition pruning: a row is never touched before it is created.
                ->where('created_at', '<=', $now->subSeconds(self::WAIT_SECONDS))
                ->where('updated_at', '<=', $now->subSeconds(self::WAIT_SECONDS))
                ->where('updated_at', '>=', $now->subHours(self::MAX_AGE_HOURS))
                ->when($afterId !== null, static fn ($query) => $query->where('id', '>', $afterId))
                ->orderBy('id')
                ->limit(self::BATCH)
                ->get();

            foreach ($candidates as $message) {
                $afterId = $message->identifier();
                $seen++;
                $conversationId = (string) $message->conversation_id;
                $inLane[$conversationId] ??= $this->lanes->entries($conversationId);

                if (in_array($message->identifier(), $inLane[$conversationId], true)) {
                    // In its lane — make sure the worker can find the lane.
                    if (! isset($indexed[$conversationId])) {
                        $this->lanes->ensureIndexed($conversationId);
                        $indexed[$conversationId] = true;
                    }

                    continue;
                }

                if ($this->droppedOnPurpose($message)) {
                    continue;
                }

                // FR-15: never out of order. A newer reply of this chat has gone to the
                // customer already; this one is not sent after it. It is marked failed, so
                // a person sees it and decides ("Send again" is FR-13's manual retry).
                if (! self::askedForAgain($message) && $this->newerOneWasSent($message)) {
                    $this->markOvertaken($message, $now);
                    $overtaken++;

                    continue;
                }

                // An older reply of this chat still waits for its retry: nothing newer
                // goes back before it.
                if (isset($waiting[$conversationId])) {
                    continue;
                }

                if (! $this->due($message, $now)) {
                    if ($this->retryIsPending($message)) {
                        $waiting[$conversationId] = true;
                    }

                    continue;
                }

                $this->lanes->putInOrder($conversationId, $message->identifier());
                $inLane[$conversationId][] = $message->identifier();
                $back++;
            }
        } while ($candidates->count() === self::BATCH && $seen < self::MAX_ROWS);

        if ($back > 0 || $overtaken > 0 || $seen >= self::MAX_ROWS) {
            Log::warning('replies that were in no lane were put back', [
                'metric' => 'messaging.outbound.lane_repaired',
                'count' => $back,
                'not_sent_because_a_newer_reply_went_first' => $overtaken,
                'stopped_at_the_row_limit' => $seen >= self::MAX_ROWS,
            ]);
        }

        return $back;
    }

    /**
     * The oldest reply of this chat that was written before `$head` and has not been tried yet, wherever its
     * entry is: behind `$head`, or in no lane because its job is still on its way (FR-15: a chat's replies
     * leave in the order they were written, and that order is in the rows, not in the jobs).
     *
     * Out stay: a row that repair() will not send either (a newer one has passed it and nobody waits for it any
     * more), one older than a day, and a later part of a split text behind a part that is not sent: that part
     * decides for it (LaneWorker::earlierUnsentPart).
     */
    public function olderOneThatWaits(Message $head, CarbonImmutable $now): ?Message
    {
        return Message::query()
            ->where('conversation_id', $head->conversation_id)
            ->where('direction', 'out')
            ->where('delivery_state', DeliveryState::Queued->value)
            ->where('created_at', '>=', $now->subHours(self::MAX_AGE_HOURS))
            ->where('id', '<', $head->identifier())
            ->orderBy('id')
            ->get()
            ->first(fn (Message $older): bool => ! $this->behindAnUnsentPart($older) && $this->willBeSent($older, $now));
    }

    /**
     * It goes out sooner or later, so it goes out in its order, also when something newer has passed it: its entry
     * is there, or its job is still expected, or a person asked for it, or nothing has passed it.
     */
    private function willBeSent(Message $message, CarbonImmutable $now): bool
    {
        $touched = $message->getAttribute('updated_at');

        return ($touched instanceof DateTimeInterface && $touched > $now->subSeconds(self::WAIT_SECONDS))
            || self::askedForAgain($message)
            || ! $this->newerOneWasSent($message)
            || in_array($message->identifier(), $this->lanes->entries((string) $message->conversation_id), true);
    }

    /** A person pressed "send again" (RetryOutbound empties the error; a new reply has none): newer ones do not matter then. */
    private static function askedForAgain(Message $message): bool
    {
        return $message->delivery_state === DeliveryState::Queued->value && $message->delivery_error === [];
    }

    /**
     * Has the customer already got something NEWER in this chat: a later reply that was
     * sent, or an answer the account owner typed on the phone (stored as an inbound row
     * with the author `agent`; a note is not an answer)?
     */
    private function newerOneWasSent(Message $message): bool
    {
        return Message::query()
            ->where('conversation_id', $message->conversation_id)
            ->where('id', '>', $message->identifier())
            ->where('created_at', '>=', $message->created_at)
            ->whereNull('deleted_at')
            ->where(static function ($query): void {
                $query->where(static fn ($sent) => $sent->where('direction', 'out')
                    ->whereIn('delivery_state', [DeliveryState::Sent->value, DeliveryState::Delivered->value]))
                    ->orWhere(static fn ($phone) => $phone->where('direction', 'in')
                        ->where('author_type', 'agent')->where('kind', '<>', 'note')->where('is_internal', false));
            })
            ->exists();
    }

    /** By the state machine's own edges (a frozen contract): queued → sending → failed_final. */
    private function markOvertaken(Message $message, CarbonImmutable $now): void
    {
        $error = ['reason' => self::OVERTAKEN, 'attempts' => $message->delivery_error['attempts'] ?? 0, 'failed_at' => $now->toIso8601String()];

        DB::transaction(function () use ($message, $error): void {
            if ($message->delivery_state === DeliveryState::Queued->value) {
                $this->machine->transition($message, DeliveryState::Sending);
            }

            $this->machine->transition($message, DeliveryState::FailedFinal, $error, self::OVERTAKEN);
        });
    }

    /** A retry that is not due YET (as opposed to one that used up its attempts). */
    private function retryIsPending(Message $message): bool
    {
        $attempts = ($message->delivery_error ?? [])['attempts'] ?? 0;

        return $message->delivery_state === DeliveryState::FailedRetryable->value
            && is_int($attempts) && $attempts < DeliveryStateMachine::MAX_SEND_ATTEMPTS;
    }

    /** FR-13: a retry is due when its waiting time is over, and never after the last attempt. */
    private function due(Message $message, CarbonImmutable $now): bool
    {
        if ($message->delivery_state !== DeliveryState::FailedRetryable->value) {
            return true;
        }

        $error = $message->delivery_error ?? [];
        $attempts = $error['attempts'] ?? 0;
        $next = $error['next_attempt_at'] ?? null;

        if (! is_int($attempts) || $attempts >= DeliveryStateMachine::MAX_SEND_ATTEMPTS) {
            return false;
        }

        return ! is_string($next) || $now->greaterThanOrEqualTo(CarbonImmutable::parse($next));
    }

    /** Is an earlier part of the same split text not sent? */
    private function behindAnUnsentPart(Message $message): bool
    {
        $index = $message->splitPosition()['index'] ?? 1;

        return $index > 1 && collect($this->messages->splitParts($message))->contains(
            static fn (Message $part): bool => ($part->splitPosition()['index'] ?? 0) < $index
                && ! in_array($part->delivery_state, [DeliveryState::Sent->value, DeliveryState::Delivered->value], true),
        );
    }

    private function droppedOnPurpose(Message $message): bool
    {
        $index = $message->splitPosition()['index'] ?? 1;

        if ($index === 1) {
            return false;
        }

        foreach ($this->messages->splitParts($message) as $part) {
            if (($part->splitPosition()['index'] ?? 0) < $index && $part->delivery_state === DeliveryState::FailedFinal->value) {
                return true;
            }
        }

        return false;
    }
}
