<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Inbound;

use Closure;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * A channel may run a step of its own BEFORE NormalizeInbound. When that step is what failed, the
 * parked payload (FS-05) is not a normalizer payload, and its re-drive has to start one step
 * earlier. The channel registers how; core code never asks which channel it is (N-20).
 */
final class InboundEntryPoints
{
    /** The payload key that marks "parked before NormalizeInbound". */
    public const MARK = 'first_step';

    /** @var array<string, Closure(string, array<string, mixed>): ShouldQueue> */
    private array $jobs = [];

    /** @param Closure(string $channelRefId, array<string, mixed> $payload): ShouldQueue $job */
    public function register(string $channel, Closure $job): void
    {
        $this->jobs[$channel] = $job;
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
