<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Adapters;

/**
 * SendResult's error half (Doc 04 FR-08: error{code, retryable, retry_after?}).
 *
 * `retryable` is derived from the reason — {@see DeliveryFailureReason::retryable()} —
 * so the pair can never disagree. `retryAfterSeconds` is the waiting time
 * the channel asked for; the next try waits at least that long (Doc 05 FR-18). Zero means
 * that our own pacing refused and the channel was not asked: no attempt was used (FR-16).
 * `foreseen` is true when the adapter worked the reason out itself and the channel did not say it
 * (Doc 05 EC-08), so nothing about the channel can be learned from it (Doc 05 FR-21).
 */
final class AdapterError
{
    public function __construct(
        public readonly DeliveryFailureReason $reason,
        public readonly ?int $retryAfterSeconds = null,
        public readonly bool $foreseen = false,
    ) {}

    public function retryable(): bool
    {
        return $this->reason->retryable();
    }
}
