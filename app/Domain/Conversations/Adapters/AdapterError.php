<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Adapters;

/**
 * SendResult's error half (Doc 04 FR-08: error{code, retryable, retry_after?}).
 *
 * `retryable` is derived from the reason — {@see DeliveryFailureReason::retryable()} —
 * so the pair can never disagree. `retryAfterSeconds` is the waiting time
 * the channel asked for; it takes the place of the backoff step (Doc 05 FR-18). Zero means
 * that our own pacing refused and the channel was not asked: no attempt was used (FR-16).
 */
final class AdapterError
{
    public function __construct(
        public readonly DeliveryFailureReason $reason,
        public readonly ?int $retryAfterSeconds = null,
    ) {}

    public function retryable(): bool
    {
        return $this->reason->retryable();
    }
}
