<?php

declare(strict_types=1);

use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\Process\Process;

/*
| ADR 0043 — after the Redis server was away, pipeline() and transaction() work again BY
| THEMSELVES, in the same process, and a call that failed is never sent a second time.
|
| A REAL Redis, reached through a small forwarder (tests/Support/Network/tcp-relay.php)
| that the test stops and starts. For the client that is exactly "the server is away" and
| "the server is back", while the real server keeps its data.
*/

/** @return array{0: Closure(): Process, 1: int, 2: string} start the forwarder, its port, its cut file */
function redisForwarder(string $connection): array
{
    $port = 17000 + random_int(0, 900);
    $cutFile = sys_get_temp_dir().'/redis-forwarder-cut-'.$port;
    $host = (string) config("database.redis.{$connection}.host");
    $targetPort = (string) config("database.redis.{$connection}.port");

    $start = static function () use ($port, $host, $targetPort, $cutFile): Process {
        $process = new Process(['php', base_path('tests/Support/Network/tcp-relay.php'), (string) $port, $host, $targetPort, $cutFile]);
        $process->start();
        $process->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'listening'));

        return $process;
    };

    return [$start, $port, $cutFile];
}

/** Stop the forwarder and wait until its port really refuses: only then is "the server away". */
function stopForwarder(Process $forwarder, int $port): void
{
    $forwarder->stop(0);

    for ($i = 0; $i < 50; $i++) {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $error, 0.2);
        if ($socket === false) {
            return;
        }
        fclose($socket);
        usleep(100_000);
    }

    throw new RuntimeException("the forwarder on port {$port} did not stop");
}

/** A fresh connection of the application's own kind, through the forwarder. */
function connectionThrough(string $name, int $port): Connection
{
    config(["database.redis.{$name}.host" => '127.0.0.1', "database.redis.{$name}.port" => $port, "database.redis.{$name}.url" => null]);

    // The manager copies the settings when it is built: build a new one.
    app()->forgetInstance('redis');
    Redis::clearResolvedInstance('redis');

    return Redis::connection($name);
}

/** @return string 'ok' or the error text */
function tryOn(Connection $connection, string $how, string $key): string
{
    try {
        $connection->{$how}(static function ($redis) use ($key): void {
            $redis->incr($key);
        });

        return 'ok';
    } catch (Throwable $e) {
        return $e->getMessage();
    }
}

dataset('redis connections and calls', [
    'durable pipeline' => ['durable', 'pipeline'],
    'durable transaction' => ['durable', 'transaction'],
    'horizon pipeline' => ['horizon', 'pipeline'],
    'horizon transaction' => ['horizon', 'transaction'],
    'volatile pipeline' => ['volatile', 'pipeline'],
]);

it('works again by itself after the server was away, in the same process', function (string $name, string $how): void {
    $original = config("database.redis.{$name}");
    [$start, $port] = redisForwarder($name);
    $forwarder = $start();
    $key = 'renew-probe:'.bin2hex(random_bytes(6));

    try {
        $connection = connectionThrough($name, $port);

        expect(tryOn($connection, $how, $key))->toBe('ok');

        // The server is away: the call fails, and says so.
        stopForwarder($forwarder, $port);
        expect(tryOn($connection, $how, $key))->not->toBe('ok')
            ->and(tryOn($connection, $how, $key))->not->toBe('ok');

        // The server is back. Same process, same connection object, nobody restarts anything.
        $forwarder = $start();

        expect(tryOn($connection, $how, $key))->toBe('ok', "{$how}() on '{$name}' stays dead after the server is back")
            ->and((int) $connection->get($key))->toBe(2, 'only the two calls that reported success were carried out');

        $connection->del($key);
    } finally {
        $forwarder->stop(0);
        config(["database.redis.{$name}" => $original]);
        app()->forgetInstance('redis');
        Redis::clearResolvedInstance('redis');
    }
})->with('redis connections and calls');

it('NEVER sends a failed call a second time: the server carried it out, the client did not hear of it', function (string $how): void {
    $original = config('database.redis.durable');
    [$start, $port, $cutFile] = redisForwarder('durable');
    $forwarder = $start();
    $key = 'renew-probe:'.bin2hex(random_bytes(6));

    try {
        $connection = connectionThrough('durable', $port);
        $connection->set($key, 0);

        // The request reaches the server; the answer never reaches the client.
        touch($cutFile);
        $calls = 0;
        $error = null;
        try {
            $connection->{$how}(static function ($redis) use ($key, &$calls): void {
                $calls++;
                $redis->incr($key);
            });
        } catch (Throwable $e) {
            $error = $e;
        }
        unlink($cutFile);

        expect($error)->toBeInstanceOf(RedisException::class, 'the caller must be told that its call failed')
            ->and($calls)->toBeLessThanOrEqual(1, 'the callback was run again');

        // The next call works at once — and the counter shows nothing was repeated.
        expect(tryOn($connection, $how, $key.':next'))->toBe('ok', 'the connection stays dead after a call that was cut');

        // A pipeline is sent in one piece: the server DID carry it out, once. A transaction
        // was cut at its opening command: the server carried out nothing.
        expect((int) $connection->get($key))->toBe($how === 'pipeline' ? 1 : 0, 'the failed call was sent a second time, or the cut did not happen where this test says');

        $connection->del($key, $key.':next');
    } finally {
        @unlink($cutFile);
        $forwarder->stop(0);
        config(['database.redis.durable' => $original]);
        app()->forgetInstance('redis');
        Redis::clearResolvedInstance('redis');
    }
})->with(['pipeline', 'transaction']);

it('every Redis connection of the application is of the renewing kind', function (): void {
    foreach (array_keys(array_filter((array) config('database.redis'), 'is_array')) as $name) {
        if (in_array($name, ['options', 'clusters'], true)) {
            continue;
        }

        expect(Redis::connection($name))->toBeInstanceOf(App\Support\Redis\RenewingPhpRedisConnection::class, "connection '{$name}'");
    }
});
