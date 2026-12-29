<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Inbound;

use Closure;

/**
 * An adapter may report the line a message came in on (channelMeta connection_id), and a channel may
 * rename that line when it reconnects. The channel registers which names mean the same line; core
 * code never asks which channel it is (N-20).
 */
final class ConnectionLines
{
    /** @var array<string, Closure(string, string): non-empty-list<string>> */
    private array $resolvers = [];

    /** @param Closure(string $channelRefId, string $connectionId): non-empty-list<string> $resolver */
    public function register(string $channel, Closure $resolver): void
    {
        $this->resolvers[$channel] = $resolver;
    }

    /** @return non-empty-list<string> */
    public function sameLine(string $channel, string $channelRefId, string $connectionId): array
    {
        return isset($this->resolvers[$channel])
            ? ($this->resolvers[$channel])($channelRefId, $connectionId)
            : [$connectionId];
    }
}
