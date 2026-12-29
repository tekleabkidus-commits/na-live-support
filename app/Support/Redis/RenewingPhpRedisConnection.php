<?php

declare(strict_types=1);

namespace App\Support\Redis;

use Closure;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Redis;
use RedisException;
use Throwable;

/**
 * A Redis connection that gets a NEW client when the old one is dead — also in pipeline()
 * and transaction() (ADR 0043).
 *
 * Laravel renews a broken client in command() only, and only AFTER a command has failed.
 * A long-lived process (a web worker, `lanes:work`, the relay, the scheduler) that uses
 * pipeline() or transaction() — Horizon does, for its bookkeeping after every push —
 * otherwise keeps the dead client after the cache was away, and fails on every later call
 * until the process is restarted.
 *
 * THE RULES. None of them sends anything a second time.
 *
 *  1. AFTER A QUIET PERIOD (no good answer for QUIET_SECONDS) the next call first sends
 *     one PING, which waits PING_SECONDS at most. If the PING fails, a new client is
 *     built, and only then the call is sent — once. So "the connection broke while this
 *     process was idle" costs one or two seconds, not a failed call.
 *  2. BEFORE a pipeline or transaction starts: if the client says it is not connected, a
 *     new client is built. Nothing was sent yet.
 *  3. When a pipeline or transaction FAILS: a new client is built for the NEXT call, and
 *     the error is thrown on. The failed call is NEVER sent again here: nobody can know
 *     how much of it the server carried out. The caller decides.
 *  4. WATCH: a new client would not hold the watch, and the transaction would run without
 *     its guard. While a watch is open, a dead client is NOT replaced: the call throws.
 *
 * WHAT IS LEFT: a break within QUIET_SECONDS of the last good answer still fails one call.
 *
 * pipeline() and transaction() WITHOUT a callback hand out the raw client. The rules then
 * cover the start only; what the caller does with the raw client afterwards is its own.
 */
final class RenewingPhpRedisConnection extends PhpRedisConnection
{
    public const WATCH_LOST = 'The Redis connection was lost while a WATCH was open: the transaction is not run without its guard.';

    /** The PING of rule 1 waits this long for its answer, not the connection's read time limit. */
    public const PING_SECONDS = 1.0;

    /** No good answer for longer than this: PING before the next call. */
    public const QUIET_SECONDS = 2.0;

    /** @var (Closure(): float)|null seconds on a clock that only goes forward; null = hrtime */
    private ?Closure $clock = null;

    private float $lastGoodAnswerAt = 0.0;

    /** A WATCH is open on the client. */
    private bool $watching = false;

    /** The client was replaced, or a command failed, while a WATCH was open. */
    private bool $watchLost = false;

    /** Inside pingAfterQuiet(), or inside the callback of a pipeline or transaction. */
    private int $busy = 0;

    /**
     * @param  Redis  $client
     * @param  array<mixed>  $config
     */
    public function __construct($client, ?callable $connector = null, array $config = [])
    {
        parent::__construct($client, $connector, $config);

        $this->lastGoodAnswerAt = $this->now();
    }

    /** For tests: the clock is given from outside. */
    public function useClock(Closure $clock): void
    {
        $this->clock = $clock;
        $this->lastGoodAnswerAt = $this->now();
    }

    /**
     * @param  string  $method
     * @param  array<mixed>  $parameters
     * @return mixed
     */
    public function command($method, array $parameters = [])
    {
        $name = strtolower($method);

        $this->pingAfterQuiet();

        try {
            $result = parent::command($method, $parameters);
        } catch (RedisException $e) {
            // Laravel may have built a new client just now: an open watch is gone.
            $this->watchLost = $this->watching;

            throw $e;
        }

        $this->lastGoodAnswerAt = $this->now();

        if ($name === 'watch') {
            $this->watching = true;
        } elseif ($name === 'unwatch' || $name === 'exec' || $name === 'discard') {
            $this->watching = $this->watchLost = false;
        }

        return $result;
    }

    /**
     * @return Redis|array<mixed>
     */
    public function pipeline(?callable $callback = null)
    {
        $this->pingAfterQuiet();
        $this->renewIfDead();
        $this->busy++;

        try {
            $result = parent::pipeline($callback);
            $this->lastGoodAnswerAt = $this->now();

            return $result;
        } catch (RedisException $e) {
            $this->renewIfDead(quietly: true);

            throw $e;
        } finally {
            $this->busy--;
        }
    }

    /**
     * @return Redis|array<mixed>
     */
    public function transaction(?callable $callback = null)
    {
        $this->pingAfterQuiet();
        $this->renewIfDead();

        if ($this->watchLost) {
            $this->watching = $this->watchLost = false;

            throw new RedisException(self::WATCH_LOST);
        }

        $this->busy++;

        try {
            $result = parent::transaction($callback);
            $this->lastGoodAnswerAt = $this->now();

            return $result;
        } catch (RedisException $e) {
            $this->renewIfDead(quietly: true);

            throw $e;
        } finally {
            $this->busy--;

            if ($callback !== null) {
                $this->watching = $this->watchLost = false;
            }
        }
    }

    /** Rule 1. */
    private function pingAfterQuiet(): void
    {
        if ($this->busy > 0 || $this->now() - $this->lastGoodAnswerAt <= self::QUIET_SECONDS) {
            return;
        }

        $this->busy++;

        // The PING has its own, short time limit; a real command keeps the connection's.
        // A PING that is slower than that only costs a new client.
        $asked = $this->client;
        $usual = null;

        try {
            $usual = $asked->getOption(Redis::OPT_READ_TIMEOUT);
            $asked->setOption(Redis::OPT_READ_TIMEOUT, self::PING_SECONDS);

            // Through Laravel's command(): it builds a new client when this one is broken.
            parent::command('ping');
            $this->lastGoodAnswerAt = $this->now();
        } catch (Throwable) {
            // The PING showed the break. Nothing of the caller's was sent.
            if ($this->watching) {
                $this->watchLost = true;
            }

            // A client that did not answer in time is not used again, whatever it says
            // of itself: its late answer would be read as the answer to the next command.
            if ($this->client === $asked) {
                try {
                    $asked->close();
                } catch (Throwable) {
                    // Already closed.
                }
            }
        } finally {
            $this->busy--;

            try {
                if ($usual !== null) {
                    $asked->setOption(Redis::OPT_READ_TIMEOUT, $usual);
                }
            } catch (Throwable) {
                // The client is gone; its successor has the connection's own limit.
            }
        }

        // A new client now, if Laravel could not build one — or, when the cache is still
        // away, the error of that attempt. With an open watch: the error of rule 4.
        $this->renewIfDead();
    }

    /**
     * Rules 2 to 4.
     *
     * @param  bool  $quietly  after a failure: the cache may still be away, and the error
     *                         the caller must see is the one of its own call
     */
    private function renewIfDead(bool $quietly = false): void
    {
        if ($this->connector === null) {
            return;
        }

        try {
            if ($this->client->isConnected()) {
                return;
            }

            if ($this->watching && ! $quietly) {
                $this->watching = $this->watchLost = false;

                throw new RedisException(self::WATCH_LOST);
            }

            $client = ($this->connector)();

            if ($client instanceof Redis) {
                $this->client = $client;
                $this->watchLost = $this->watching;
                $this->lastGoodAnswerAt = $this->now();
            }
        } catch (Throwable $e) {
            if (! $quietly) {
                throw $e;
            }
        }
    }

    private function now(): float
    {
        return $this->clock !== null ? ($this->clock)() : hrtime(true) / 1e9;
    }
}
