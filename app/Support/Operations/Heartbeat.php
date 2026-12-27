<?php

declare(strict_types=1);

namespace App\Support\Operations;

use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * "I am still running", said by the processes that have no other sign of life (ADR 0026).
 *
 * On a managed host they run on another machine, so nobody can look at the process list:
 * the relay, the lanes and the scheduler leave a mark that `ops:doctor` reads. The age
 * comes from the mark's remaining lifetime on the store itself, never from a clock (C-11).
 *
 * In the queue store, not the cache: the cache may throw entries away when it is full,
 * and a healthy process would then look dead. A mark is never worth a crash, so a store
 * that cannot be reached is ignored here — the process itself will say so soon enough.
 */
final class Heartbeat
{
    public const RELAY = 'event relay';

    public const LANES = 'message lanes';

    public const SCHEDULER = 'scheduler';

    private const LIFETIME_SECONDS = 3600;

    private const EVERY_SECONDS = 15;

    /** @var array<string, float> name → monotonic seconds of the last mark */
    private static array $lastBeat = [];

    public static function beat(string $name): void
    {
        $now = hrtime(true) / 1e9;
        if ($now - (self::$lastBeat[$name] ?? -INF) < self::EVERY_SECONDS) {
            return;
        }
        self::$lastBeat[$name] = $now;

        try {
            Redis::connection('durable')->command('setex', [self::key($name), self::LIFETIME_SECONDS, '1']);
        } catch (Throwable) {
            // See the class docblock.
        }
    }

    /** Seconds since the last mark; null when there is none (or it is over an hour old). */
    public static function age(string $name): ?int
    {
        $left = Redis::connection('durable')->command('ttl', [self::key($name)]);

        return is_int($left) && $left >= 0 ? self::LIFETIME_SECONDS - $left : null;
    }

    /** For tests: forget when this process last wrote. */
    public static function reset(): void
    {
        self::$lastBeat = [];
    }

    private static function key(string $name): string
    {
        return 'platform:heartbeat:'.str_replace(' ', '-', $name);
    }
}
