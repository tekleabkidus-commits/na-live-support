<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Inbound;

use Closure;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * A channel may run a step of its own BEFORE NormalizeInbound. When that step is what failed, the
 * parked payload (FS-05) is not a normalizer payload, and its re-drive has to start one step
 * earlier. A payload can also have become out of date while it was parked, whichever step failed.
 * The channel registers both; core code never asks which channel it is (N-20).
 */
final class InboundEntryPoints
{
    /** The payload key that marks "parked before NormalizeInbound". */
    public const MARK = 'first_step';

    /** @var array<string, Closure(string, array<string, mixed>): ShouldQueue> */
    private array $jobs = [];

    /** @var array<string, Closure(string, array<string, mixed>): array<string, mixed>> */
    private array $refreshers = [];

    /**
     * @param  Closure(string $channelRefId, array<string, mixed> $payload): ShouldQueue  $job
     * @param  Closure(string $channelRefId, array<string, mixed> $payload): array<string, mixed>  $refresh
     */
    public function register(string $channel, Closure $job, Closure $refresh): void
    {
        $this->jobs[$channel] = $job;
        $this->refreshers[$channel] = $refresh;
    }

    /**
     * The parked payload as it has to be processed today.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws DeadLetterLineClosed when it cannot be processed now
     */
    public function refresh(string $channel, string $channelRefId, array $payload): array
    {
        return isset($this->refreshers[$channel]) ? ($this->refreshers[$channel])($channelRefId, $payload) : $payload;
    }

    /**
     * The first-step job of a parked payload; null when NormalizeInbound parked it.
     *
     * @param  array<string, mixed>  $payload
     */
    public function jobFor(string $channel, string $channelRefId, array $payload): ?ShouldQueue
    {
        return ($payload[self::MARK] ?? false) === true && isset($this->jobs[$channel])
            ? ($this->jobs[$channel])($channelRefId, $payload)
            : null;
    }
}
