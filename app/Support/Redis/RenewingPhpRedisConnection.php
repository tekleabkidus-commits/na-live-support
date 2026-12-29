<?php

declare(strict_types=1);

namespace App\Support\Redis;

use Illuminate\Redis\Connections\PhpRedisConnection;
use Redis;
use RedisException;
use Throwable;

/**
 * A Redis connection whose pipeline() and transaction() get a NEW client when the old one
 * is dead (ADR 0043).
 *
 * Laravel renews a broken client in command() only. A long-lived process (a web worker,
 * a queue worker, `lanes:work`, the relay) that uses pipeline() or transaction() — Horizon
 * does, for its bookkeeping around every job — otherwise keeps the dead client after the
 * cache was away, and fails on every later call until the process is restarted.
 *
 * TWO RULES, and nothing more:
 *
 *  1. BEFORE a pipeline or transaction starts: if the client says it is not connected, a
 *     new client is built. Nothing was sent yet, so nothing can be carried out twice.
 *  2. When a pipeline or transaction FAILS with a dead client: a new client is built for
 *     the NEXT call, and the error is thrown on. The failed call is NEVER sent again here:
 *     nobody can know how much of it the server carried out. The caller decides.
 */
final class RenewingPhpRedisConnection extends PhpRedisConnection
{
    /**
     * @return Redis|array<mixed>
     */
    public function pipeline(?callable $callback = null)
    {
        $this->renewIfDead();

        try {
            return parent::pipeline($callback);
        } catch (RedisException $e) {
            $this->renewIfDead(quietly: true);

            throw $e;
        }
    }

    /**
     * @return Redis|array<mixed>
     */
    public function transaction(?callable $callback = null)
    {
        $this->renewIfDead();

        try {
            return parent::transaction($callback);
        } catch (RedisException $e) {
            $this->renewIfDead(quietly: true);

            throw $e;
        }
    }

    /**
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

            $client = ($this->connector)();

            if ($client instanceof Redis) {
                $this->client = $client;
            }
        } catch (Throwable $e) {
            if (! $quietly) {
                throw $e;
            }
        }
    }
}
