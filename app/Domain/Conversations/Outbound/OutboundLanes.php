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
     * it (UUIDv7 ids sort by time, C-11), else at the tail. For a row that waits — a normal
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

    /**
     * Take ONE entry out: the one the worker decided on (it reached a terminal state), by its id.
     * Never "whatever is in front": that can be the next reply by then, and it would be lost from
     * the lane and overtaken (FR-15). An id that is gone already is no error. An emptied lane
     * leaves the index in the same step, so a reply pushed in between keeps its index entry.
     */
    public function remove(string $conversationId, string $messageId): void
    {
        $this->redis->connection(self::CONNECTION)->command('eval', [
            <<<'LUA'
                redis.call('LREM', KEYS[1], 1, ARGV[1])
                if redis.call('LLEN', KEYS[1]) == 0 then redis.call('SREM', KEYS[2], ARGV[2]) end
                return 1
            LUA,
            [$this->laneKey($conversationId), $this->indexKey(), $messageId, $conversationId],
            2,
        ]);
    }

    /**
     * FR-15's lane-skip: this entry moves to the TAIL so the lane drains past it; its own
     * retries continue on their backoff schedule from back there. One step, by its id, and an
     * entry that is gone already is not brought back.
     */
    public function moveToTail(string $conversationId, string $messageId): void
    {
        $this->redis->connection(self::CONNECTION)->command('eval', [
            <<<'LUA'
                if redis.call('LREM', KEYS[1], 1, ARGV[1]) == 1 then redis.call('RPUSH', KEYS[1], ARGV[1]) end
                return 1
            LUA,
            [$this->laneKey($conversationId), $messageId],
            1,
        ]);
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
