<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Outbound;

use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Redis\Factory as RedisFactory;

/**
 * FR-15/T-02's per-conversation FIFO lanes: Redis lists `lane:{conversation}` on
 * redis-durable (a lane entry is a promise to send — it must survive a restart;
 * volatile's eviction would silently drop queued sends). An index SET tracks
 * which lanes are non-empty so the worker round-robins without KEYS scans.
 *
 * The lane holds MESSAGE IDS only; all message truth stays in Postgres. A lane
 * entry whose row is missing or already terminal is popped and skipped — the
 * list is a work queue, never a source of truth (C-07's spirit on durable).
 */
final class OutboundLanes
{
    private const CONNECTION = 'durable';

    public function __construct(
        private readonly RedisFactory $redis,
        private readonly TenantContext $context,
    ) {}

    /** All ids in one RPUSH: the parts of a split text enter the lane together, in order. */
    public function push(string $conversationId, string ...$messageIds): void
    {
        $connection = $this->redis->connection(self::CONNECTION);

        $connection->command('rpush', [$this->laneKey($conversationId), ...array_values($messageIds)]);
        $connection->command('sadd', [$this->indexKey(), $conversationId]);
    }

    /**
     * Every id the lane holds, head first. For the two callers that must not add a second
     * entry for one row (LaneRepair, a repeated compose); lanes are short.
     *
     * @return list<string>
     */
    public function entries(string $conversationId): array
    {
        $entries = $this->redis->connection(self::CONNECTION)
            ->command('lrange', [$this->laneKey($conversationId), 0, -1]);

        return is_array($entries) ? array_values(array_filter($entries, 'is_string')) : [];
    }

    /**
     * Put a row back where it belongs: in front of the first entry that was written after
     * it (UUIDv7 ids sort by time, C-11), else at the tail. For LaneRepair only — a normal
     * push is always the newest row. Also (re)writes the index entry.
     */
    public function putInOrder(string $conversationId, string $messageId): void
    {
        $connection = $this->redis->connection(self::CONNECTION);
        $placed = false;

        foreach ($this->entries($conversationId) as $entry) {
            if (strcmp($entry, $messageId) > 0) {
                $length = $connection->command('linsert', [$this->laneKey($conversationId), 'before', $entry, $messageId]);
                $placed = is_int($length) && $length > 0;

                break;
            }
        }

        if (! $placed) {
            $connection->command('rpush', [$this->laneKey($conversationId), $messageId]);
        }

        $connection->command('sadd', [$this->indexKey(), $conversationId]);
    }

    /** A lane that holds rows must be in the index, or the worker never visits it. Safe to repeat. */
    public function ensureIndexed(string $conversationId): void
    {
        $this->redis->connection(self::CONNECTION)->command('sadd', [$this->indexKey(), $conversationId]);
    }

    public function peekHead(string $conversationId): ?string
    {
        $head = $this->redis->connection(self::CONNECTION)
            ->command('lindex', [$this->laneKey($conversationId), 0]);

        return is_string($head) ? $head : null;
    }

    /** Pop the head (it reached a terminal state); deindex an emptied lane. */
    public function popHead(string $conversationId): void
    {
        $connection = $this->redis->connection(self::CONNECTION);

        $connection->command('lpop', [$this->laneKey($conversationId)]);

        $length = $connection->command('llen', [$this->laneKey($conversationId)]);

        if (! is_int($length) || $length === 0) {
            $connection->command('srem', [$this->indexKey(), $conversationId]);
        }
    }

    /**
     * FR-15's lane-skip: the stuck head moves to the TAIL so the lane drains past
     * it; its own retries continue on their backoff schedule from back there.
     */
    public function demoteHead(string $conversationId): void
    {
        $connection = $this->redis->connection(self::CONNECTION);

        $head = $connection->command('lpop', [$this->laneKey($conversationId)]);

        if (is_string($head)) {
            $connection->command('rpush', [$this->laneKey($conversationId), $head]);
        }
    }

    /** @return list<string> conversation ids with pending sends, for round-robin */
    public function activeLanes(): array
    {
        $members = $this->redis->connection(self::CONNECTION)->command('smembers', [$this->indexKey()]);

        $lanes = is_array($members) ? array_values(array_filter($members, 'is_string')) : [];
        sort($lanes); // deterministic visit order; fairness comes from one-attempt-per-lane-per-cycle

        return $lanes;
    }

    private function laneKey(string $conversationId): string
    {
        return sprintf('t:%s:lane:%s', $this->context->tenantId(), $conversationId);
    }

    private function indexKey(): string
    {
        return sprintf('t:%s:lanes', $this->context->tenantId());
    }
}
