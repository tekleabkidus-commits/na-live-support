<?php

declare(strict_types=1);

namespace App\Support\Redis;

use Closure;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Redis;
use RedisException;
use Throwable;

/**
 * A Redis connection that never goes on with a client it cannot trust (ADR 0043).
 *
 * Laravel renews a broken client in command() only, only for some error texts, and only
 * if the new client can be built at that moment. A long-lived process (a web worker,
 * `lanes:work`, the relay, the scheduler) otherwise keeps a client that is dead, or one
 * that is in the middle of something, and fails or answers wrongly on every later call
 * until the process is restarted.
 *
 * THE RULES. None of them sends anything a second time.
 *
 *  1. A CALL THAT THROWS — whatever it throws — ENDS ITS CLIENT. The client is closed and
 *     never used again; the next call builds a new one. The client is not asked whether
 *     it still feels connected: after a failure nobody can know what is still on its way
 *     to it (a late answer would be read as the answer to the next question), or in what
 *     mode it was left (a pipeline or transaction that the caller's own code broke off).
 *     This holds for command(), pipeline(), transaction() and the scan family.
 *  2. AFTER A QUIET PERIOD (no good answer for QUIET_SECONDS) the next call first sends
 *     one PING, which waits PING_SECONDS at most. Only the answer PONG is a good answer;
 *     anything else, or none, ends the client (rule 1), and the call is sent on a new
 *     one — once. So "the connection broke while this process was idle" costs one or two
 *     seconds, not a failed call.
 *  3. The failed call itself is NEVER sent again here: nobody can know how much of it the
 *     server carried out. The caller decides.
 *  4. WATCH: a new client does not hold the watch, and the transaction would run without
 *     its guard. When the client ended while a watch was open, the next transaction is
 *     not run: it throws, also when Laravel has put a new client in its place at once.
 *
 * WHAT IS LEFT: a connection that breaks without a word within QUIET_SECONDS of its last
 * good answer makes one call wait for the connection's read time limit, and fail.
 *
 * pipeline() and transaction() WITHOUT a callback hand out the raw client. The rules then
 * cover the start only; what the caller does with the raw client afterwards is its own.
 * subscribe() and psubscribe() go to the raw client as well; nothing in the application
 * calls them (RedisClientRenewsTest holds that).
 */
final class RenewingPhpRedisConnection extends PhpRedisConnection
{
    public const WATCH_LOST = 'The Redis connection was lost while a WATCH was open: the transaction is not run without its guard.';

    /** The PING of rule 2 waits this long for its answer, not the connection's read time limit. */
    public const PING_SECONDS = 1.0;

    /** No good answer for longer than this: PING before the next call. */
    public const QUIET_SECONDS = 2.0;

    /** @var (Closure(): float)|null seconds on a clock that only goes forward; null = hrtime */
    private ?Closure $clock = null;

    private float $lastGoodAnswerAt = 0.0;

    /** A WATCH is open on the client. */
    private bool $watching = false;

    /** The client ended, or was replaced, while a WATCH was open. */
    private bool $watchLost = false;

    /** Inside the callback of a pipeline or transaction. */
    private int $busy = 0;

    /** Rule 1 ended the client: it is closed, and the next call builds a new one. */
    private bool $ended = false;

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

        $result = $this->onATrustedClient(fn () => parent::command($method, $parameters));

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
        /** @var Redis|array<mixed> */
        return $this->onATrustedClient(fn () => parent::pipeline($callback), busy: true);
    }

    /**
     * @return Redis|array<mixed>
     */
    public function transaction(?callable $callback = null)
    {
        try {
            /** @var Redis|array<mixed> */
            return $this->onATrustedClient(function () use ($callback) {
                // Rule 4, after a new client may just have been built.
                if ($this->watchLost) {
                    throw new RedisException(self::WATCH_LOST);
                }

                return parent::transaction($callback);
            }, busy: true);
        } finally {
            if ($callback !== null || $this->watchLost) {
                $this->watching = $this->watchLost = false;
            }
        }
    }

    /**
     * @param  mixed  $cursor
     * @param  array<mixed>  $options
     * @return mixed
     */
    public function scan($cursor, $options = [])
    {
        return $this->onATrustedClient(fn () => parent::scan($cursor, $options));
    }

    /**
     * @param  string  $key
     * @param  mixed  $cursor
     * @param  array<mixed>  $options
     * @return mixed
     */
    public function zscan($key, $cursor, $options = [])
    {
        return $this->onATrustedClient(fn () => parent::zscan($key, $cursor, $options));
    }

    /**
     * @param  string  $key
     * @param  mixed  $cursor
     * @param  array<mixed>  $options
     * @return mixed
     */
    public function hscan($key, $cursor, $options = [])
    {
        return $this->onATrustedClient(fn () => parent::hscan($key, $cursor, $options));
    }

    /**
     * @param  string  $key
     * @param  mixed  $cursor
     * @param  array<mixed>  $options
     * @return mixed
     */
    public function sscan($key, $cursor, $options = [])
    {
        return $this->onATrustedClient(fn () => parent::sscan($key, $cursor, $options));
    }

    /**
     * Rules 1 to 3 around one call.
     *
     * @template T
     *
     * @param  Closure(): T  $call
     * @param  bool  $busy  the call runs the caller's own code (a callback): no PING inside it
     * @return T
     */
    private function onATrustedClient(Closure $call, bool $busy = false)
    {
        $this->pingAfterQuiet();
        $this->newClientIfEnded();

        $asked = $this->client;
        $this->busy += $busy ? 1 : 0;

        try {
            $result = $call();
        } catch (Throwable $e) {
            $this->end($asked);

            throw $e;
        } finally {
            $this->busy -= $busy ? 1 : 0;
        }

        $this->lastGoodAnswerAt = $this->now();

        return $result;
    }

    /** Rule 2. */
    private function pingAfterQuiet(): void
    {
        if ($this->busy > 0 || $this->ended || $this->now() - $this->lastGoodAnswerAt <= self::QUIET_SECONDS) {
            return;
        }

        $asked = $this->client;
        $usual = null;

        try {
            // The PING has its own, short time limit; a real command keeps the connection's.
            $usual = $asked->getOption(Redis::OPT_READ_TIMEOUT);
            $asked->setOption(Redis::OPT_READ_TIMEOUT, self::PING_SECONDS);

            // Asked of the client itself: nothing in between may put another client in
            // its place and so hide what this one answered.
            $answer = $asked->ping();

            if ($answer !== true && $answer !== 'PONG' && $answer !== '+PONG') {
                throw new RedisException('The answer to PING was not PONG.');
            }

            $asked->setOption(Redis::OPT_READ_TIMEOUT, $usual);
            $this->lastGoodAnswerAt = $this->now();
        } catch (Throwable) {
            // Nothing of the caller's was sent. The call goes to a new client.
            $this->end($asked);
        }
    }

    /**
     * Rule 1: this client is closed and never used again.
     *
     * @param  Redis  $asked  the client the failed call was sent on
     */
    private function end($asked): void
    {
        // Rule 4, here and not where the new client is built: Laravel may have built it already.
        if ($this->watching) {
            $this->watchLost = true;
        }

        try {
            // isConnected() asks nobody. close() on a client that is gone would open a new
            // connection only to close it, and wait for the server to do so.
            if ($asked->isConnected()) {
                $asked->close();
            }
        } catch (Throwable) {
            // Already closed.
        }

        // Laravel may have put a new client in its place while the call failed. That one
        // was never asked anything; it is kept.
        if ($this->client === $asked) {
            $this->ended = true;
        }
    }

    /** A new client in place of one that rule 1 ended, or that was closed from outside. */
    private function newClientIfEnded(): void
    {
        if ($this->connector === null || (! $this->ended && $this->client->isConnected())) {
            return;
        }

        // While the server is away this throws, and the caller sees that error.
        $client = ($this->connector)();

        if ($client instanceof Redis) {
            $this->client = $client;
            $this->ended = false;
            $this->lastGoodAnswerAt = $this->now();

            // Rule 4: the new client does not hold the watch.
            if ($this->watching) {
                $this->watchLost = true;
            }
        }
    }

    private function now(): float
    {
        return $this->clock !== null ? ($this->clock)() : hrtime(true) / 1e9;
    }
}
