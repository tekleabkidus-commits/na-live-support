<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Outbound;

use App\Domain\Conversations\Adapters\DeliveryFailureReason;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Events\EventPublisher;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Support\Facades\DB;

/**
 * FS-01's health signal (Doc 04; event name filed as interpretation A-4;
 * schema_version 2 and the transition-only canonical home are ruling A-22,
 * S23 plan approval): `channel.health.changed` fires on TRANSITION, never
 * per failure — a total channel outage produces one `down` event when the
 * streak crosses the threshold and one `healthy` event on the first
 * successful send after it. v2's status vocabulary is healthy|degraded|down
 * (Doc 05 FR-29); this tracker's binary view maps up->healthy, down->down —
 * `degraded` belongs to Doc 05's threshold rollup (its producer registers at
 * S23 step 11).
 *
 * Only CHANNEL-CLASS failures count (network_error, channel_unavailable, delivery_unknown):
 * blocked-by-user is a conversation fact and invalid content a payload fact —
 * neither says anything about the channel being alive. Rate limiting is the
 * channel WORKING as designed.
 *
 * The streak lives in redis-volatile (C-07 prefix + TTL; operational signal,
 * never source of truth — an evicted streak means at worst a re-announced
 * transition). Events go through the outbox in their own transaction, the
 * LaneWorker's laneSkip precedent. Doc 05/13 own the surfaces that render
 * these events (FS-01's own words); Doc 18 owns alert routing.
 *
 * FS-01's "automatic drain on recovery": the hash also counts how often the channel came
 * BACK. A failed reply remembers the number it saw; when the number has changed, LaneWorker
 * tries that reply at once instead of waiting out its retry time. A number and no time,
 * because the clocks of two servers may differ (C-11). It counts after a streak as well as
 * after `down`: Doc 05's rollup writes the same status from its own thresholds.
 */
final class ChannelHealthTracker
{
    /** Consecutive channel-class failures before a channel is called down. */
    public const DOWN_AFTER_FAILURES = 3;

    /** After so long without a failed send, the failed sends are past. A waiting reply is tried at least every ten minutes (FR-13). */
    public const PAST_AFTER_SECONDS = 900;

    private const TTL_SECONDS = 86_400;

    private const CONNECTION = 'volatile';

    /** How often this channel came back. */
    private const RECOVERIES = 'recoveries';

    /** 1 = the channel answered a question since the last send that worked. */
    private const ANSWERED = 'answered';

    /** When the last send failed because the channel was away: seconds, the clock of the database (C-11). */
    private const FAILED_AT = 'failed_at';

    public function __construct(
        private readonly RedisFactory $redis,
        private readonly TenantContext $context,
        private readonly EventPublisher $events,
        private readonly AuditLogger $audit,
    ) {}

    public function observeSuccess(string $channel, string $channelRefId): void
    {
        $connection = $this->redis->connection(self::CONNECTION);
        $key = $this->key($channel, $channelRefId);

        $state = $connection->command('hget', [$key, 'status']);

        if ($this->wasAway($channel, $channelRefId)) {
            $connection->command('hincrby', [$key, self::RECOVERIES, 1]);
        }

        $connection->command('hset', [$key, 'status', 'up', 'streak', 0, self::ANSWERED, 0]);
        $connection->command('expire', [$key, self::TTL_SECONDS]);

        if ($state === 'down') {
            $this->announce($channel, $channelRefId, 'healthy'); // A-22: v2 vocabulary
        }
    }

    public function observeFailure(string $channel, string $channelRefId, ?DeliveryFailureReason $reason): void
    {
        if (! self::saysTheChannelIsAway($reason)) {
            return;
        }

        $connection = $this->redis->connection(self::CONNECTION);
        $key = $this->key($channel, $channelRefId);

        if (! $this->lastFailureIsRecent($key)) {
            $connection->command('hset', [$key, 'streak', 0]);
        }
        $incremented = $connection->command('hincrby', [$key, 'streak', 1]);
        $streak = is_numeric($incremented) ? (int) $incremented : 0;
        $connection->command('hset', [$key, self::FAILED_AT, $this->databaseSeconds()]);
        $connection->command('expire', [$key, self::TTL_SECONDS]);

        $state = $connection->command('hget', [$key, 'status']);

        if ($streak >= self::DOWN_AFTER_FAILURES && $state !== 'down') {
            $connection->command('hset', [$key, 'status', 'down']);
            $this->announce($channel, $channelRefId, 'down');
        }
    }

    /**
     * The channel answered a question that is not a send (Doc 05 FR-29's poll). With one chat
     * open nothing else would notice that it is back. The waiting replies are tried; the channel
     * is called healthy only when one of them arrives. Once per outage: if the channel answers
     * questions but takes no messages, the replies keep their remaining retries.
     */
    public function observeAnswer(string $channel, string $channelRefId): void
    {
        $connection = $this->redis->connection(self::CONNECTION);
        $key = $this->key($channel, $channelRefId);

        if (! $this->wasAway($channel, $channelRefId) || $connection->command('hget', [$key, self::ANSWERED]) === '1') {
            return;
        }

        $connection->command('hincrby', [$key, self::RECOVERIES, 1]);
        $connection->command('hset', [$key, self::ANSWERED, 1]);
        $connection->command('expire', [$key, self::TTL_SECONDS]);
    }

    /** 0 also when the number was evicted: then a waiting reply keeps its retry time. */
    public function recoveries(string $channel, string $channelRefId): int
    {
        $count = $this->redis->connection(self::CONNECTION)->command('hget', [$this->key($channel, $channelRefId), self::RECOVERIES]);

        return is_numeric($count) ? (int) $count : 0;
    }

    /** The last sends failed because the channel was away, the latest of them just now, and none has arrived since. */
    public function sendsFail(string $channel, string $channelRefId): bool
    {
        return $this->streakIsFull($channel, $channelRefId) && $this->lastFailureIsRecent($this->key($channel, $channelRefId));
    }

    /** "up" or "down", what the window sweep reads; null when the cache has nothing. */
    public function status(string $channel, string $channelRefId): ?string
    {
        $status = $this->redis->connection(self::CONNECTION)->command('hget', [$this->key($channel, $channelRefId), 'status']);

        return is_string($status) ? $status : null;
    }

    /** Doc 05's rollup tells its result, so that the two never disagree about what the window sweep pauses on. */
    public function converge(string $channel, string $channelRefId, bool $down): void
    {
        $connection = $this->redis->connection(self::CONNECTION);
        $key = $this->key($channel, $channelRefId);

        $connection->command('hset', [$key, 'status', $down ? 'down' : 'up']);
        $connection->command('expire', [$key, self::TTL_SECONDS]);
    }

    private function streakIsFull(string $channel, string $channelRefId): bool
    {
        $streak = $this->redis->connection(self::CONNECTION)->command('hget', [$this->key($channel, $channelRefId), 'streak']);

        return is_numeric($streak) && (int) $streak >= self::DOWN_AFTER_FAILURES;
    }

    private function lastFailureIsRecent(string $key): bool
    {
        $failedAt = $this->redis->connection(self::CONNECTION)->command('hget', [$key, self::FAILED_AT]);

        return is_numeric($failedAt) && $this->databaseSeconds() - (int) $failedAt <= self::PAST_AFTER_SECONDS;
    }

    private function databaseSeconds(): int
    {
        $seconds = DB::scalar('SELECT extract(epoch FROM clock_timestamp())::bigint');

        return is_numeric($seconds) ? (int) $seconds : 0;
    }

    private function wasAway(string $channel, string $channelRefId): bool
    {
        return $this->status($channel, $channelRefId) === 'down' || $this->streakIsFull($channel, $channelRefId);
    }

    private function announce(string $channel, string $channelRefId, string $status): void
    {
        DB::transaction(function () use ($channel, $channelRefId, $status): void {
            $this->events->publish('channel.health.changed', [
                'tenant_id' => $this->context->tenantId(),
                'channel' => $channel,
                'channel_ref_id' => $channelRefId,
                'status' => $status,
            ]);

            $this->audit->record(
                actionKey: 'channel.health_changed',
                entity: 'channel',
                entityId: null,
                actorType: AuditActor::System,
                payload: [
                    'channel' => $channel,
                    'channel_ref_id' => $channelRefId,
                    'status' => $status,
                ],
            );
        });
    }

    public static function saysTheChannelIsAway(?DeliveryFailureReason $reason): bool
    {
        return in_array($reason, [DeliveryFailureReason::NetworkError, DeliveryFailureReason::ChannelUnavailable, DeliveryFailureReason::DeliveryUnknown], true);
    }

    private function key(string $channel, string $channelRefId): string
    {
        return sprintf('t:%s:channel-health:%s:%s', $this->context->tenantId(), $channel, $channelRefId);
    }
}
