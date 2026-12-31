<?php

declare(strict_types=1);

namespace App\Jobs\Conversations;

use App\Domain\Conversations\Outbound\OutboundLanes;
use App\Support\Tenancy\TenantAware;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * FR-12's queue leg: after the compose transaction commits (C-06 afterCommit),
 * push the message id onto its conversation's FIFO lane. This is the ONLY lane
 * producer. The family has several processes, so two of these jobs can end in either
 * order; LaneWorker looks for an older reply that still waits before it sends one (FR-15).
 *
 * Idempotent enough for at-least-once (C-09): a duplicate push would put the
 * same id in the lane twice, and the worker pops already-terminal rows without
 * sending — a wasted cycle, never a double send.
 */
final class EnqueueOutboundLane implements ShouldQueue
{
    use Queueable, TenantAware;

    public int $tries = 3;

    /** @param list<string> $laterParts the remaining parts of a split text, in order (Doc 05 FR-16) */
    public function __construct(
        public readonly string $conversationId,
        public readonly string $messageId,
        public readonly array $laterParts = [],
    ) {
        $this->captureTenant();
    }

    public function handle(OutboundLanes $lanes): void
    {
        $lanes->push($this->conversationId, $this->messageId, ...$this->laterParts);
    }
}
