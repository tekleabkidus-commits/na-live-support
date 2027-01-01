<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Outbound;

use App\Domain\Conversations\Adapters\AdapterRegistry;
use App\Domain\Conversations\Adapters\DedupesSends;
use App\Domain\Conversations\Adapters\DeliveryFailureReason;
use App\Models\Conversation;
use App\Models\Message;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * SS-04's post-crash reconciliation (Doc 04; also Doc 01 AC-03's vehicle):
 * a worker killed mid-send leaves its head in `sending`, and LaneWorker
 * deliberately HOLDS that lane. This class decides, inside FR-13's frozen
 * edges, and never by guessing (ADR 0025 — a customer never gets the same
 * message twice):
 *
 *  - external_message_id RECORDED → the channel accepted the send before the
 *    crash (the id is written before the sent transition) → `sending → sent`.
 *  - no id, and the channel recognises a repeated idempotency key (DedupesSends)
 *    → `sending → failed_retryable` with an immediate next attempt under the
 *    SAME key (T-03). A second copy is impossible at the channel.
 *  - no id, and the channel cannot promise that → `sending → failed_final`,
 *    reason `delivery_unknown`. Nothing is lost: the message stays in the thread
 *    marked failed, and a person who can look at the chat decides on the retry.
 *
 * No branch touches the lane: the row is still at its lane head (the worker died
 * before it took the row out), and the next LaneWorker cycle pops a terminal head or retries
 * a `failed_retryable` one in order.
 *
 * WHO RUNS IT: `lanes:work`, at start and on a timer, while it holds the tenant's
 * lane lock — so no other worker of this tenant can be in mid-send; a file can be, in a
 * process of its own (`lanes:send-file`), also after its worker has died.
 * `$stuckAfterSeconds` is the second guard: a row is only "stuck" once it has sat
 * in `sending` longer than any live send can take (the HTTP timeouts are shorter), a file
 * FILE_SECONDS longer.
 */
final class SendingReconciler
{
    public const DEFAULT_STUCK_AFTER_SECONDS = 60;

    /** More for a file: its process may begin late, and the upload itself may take 50 seconds. */
    private const FILE_SECONDS = 60;

    public function __construct(
        private readonly DeliveryStateMachine $machine,
        private readonly AdapterRegistry $registry,
    ) {}

    /** @return array{recovered_sent: int, requeued_retry: int, unknown: int} */
    public function reconcile(CarbonImmutable $now, int $stuckAfterSeconds = self::DEFAULT_STUCK_AFTER_SECONDS): array
    {
        $recovered = 0;
        $requeued = 0;
        $unknown = 0;

        $stuck = Message::query()
            ->where('direction', 'out')
            ->where('delivery_state', 'sending')
            ->whereRaw("updated_at <= ?::timestamptz - CASE WHEN media = '[]'::jsonb THEN 0 ELSE ? END * interval '1 second'", [$now->subSeconds($stuckAfterSeconds)->format('Y-m-d H:i:s.uP'), self::FILE_SECONDS])
            ->orderBy('id')
            ->get();

        foreach ($stuck as $message) {
            if (is_string($message->external_message_id) && $message->external_message_id !== '') {
                $this->machine->transition($message, DeliveryState::Sent);
                $recovered++;

                continue;
            }

            $priorError = $message->delivery_error ?? [];
            $priorAttempts = $priorError['attempts'] ?? 0;
            $memory = array_intersect_key($priorError, LaneWorker::MEMORY);

            if (! $this->channelDedupes($message)) {
                $this->machine->transition($message, DeliveryState::FailedFinal, [
                    'reason' => DeliveryFailureReason::DeliveryUnknown->value,
                    'attempts' => (is_int($priorAttempts) ? $priorAttempts : 0) + 1,
                    'failed_at' => $now->toIso8601String(),
                ] + $memory, DeliveryFailureReason::DeliveryUnknown->value);
                $unknown++;

                continue;
            }

            $this->machine->transition($message, DeliveryState::FailedRetryable, [
                'reason' => 'network_error',
                'attempts' => is_int($priorAttempts) ? $priorAttempts : 0,
                'first_failed_at' => is_string($priorError['first_failed_at'] ?? null)
                    ? $priorError['first_failed_at']
                    : $now->toIso8601String(),
                'next_attempt_at' => $now->toIso8601String(),
            ] + $memory);
            $requeued++;
        }

        if ($recovered + $requeued + $unknown > 0) {
            Log::warning('sending reconciliation completed', [
                'metric' => 'messaging.outbound.reconciled',
                'recovered_sent' => $recovered,
                'requeued_retry' => $requeued,
                'unknown' => $unknown,
            ]);
        }

        return ['recovered_sent' => $recovered, 'requeued_retry' => $requeued, 'unknown' => $unknown];
    }

    /** Without a key there is nothing for the channel to recognise. */
    private function channelDedupes(Message $message): bool
    {
        if ($message->client_idempotency_key === null) {
            return false;
        }

        $conversation = Conversation::query()->find($message->conversation_id);

        return $conversation instanceof Conversation
            && $this->registry->adapter($conversation->channel) instanceof DedupesSends;
    }
}
