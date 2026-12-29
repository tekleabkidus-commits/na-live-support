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

/** A port that is free now: the system is asked for one. */
function freePort(): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    if ($socket === false) {
        throw new RuntimeException('the system gave no free port');
    }
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);

    return $port;
}

/** @return array{0: Closure(): Process, 1: int, 2: string} start the forwarder, its port, its cut file */
function redisForwarder(string $connection): array
{
    $port = freePort();
    $cutFile = sys_get_temp_dir().'/redis-forwarder-cut-'.$port;
    $host = (string) config("database.redis.{$connection}.host");
    $targetPort = (string) config("database.redis.{$connection}.port");

    $start = static function () use ($port, $host, $targetPort, $cutFile): Process {
        $process = new Process(['php', base_path('tests/Support/Network/tcp-relay.php'), (string) $port, $host, $targetPort, $cutFile]);
        $process->start();
        $process->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'listening'));

        if (! $process->isRunning()) {
            throw new RuntimeException('the forwarder did not start: '.$process->getErrorOutput());
        }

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

it('HORIZON works again by itself after the queue cache was away: the real supervisor process, not restarted', function (): void {
    $original = config('database.redis.durable');
    [$start, $port] = redisForwarder('durable');
    $forwarder = $start();
    $queue = 'renew-probe-'.bin2hex(random_bytes(4));
    $file = sys_get_temp_dir().'/'.$queue.'.txt';
    touch($file);
    $lines = static fn (): string => (string) file_get_contents($file);
    $waitFor = static function (Closure $condition, int $seconds): bool {
        $deadline = hrtime(true) + $seconds * 1e9;
        while (hrtime(true) < $deadline) {
            if ($condition()) {
                return true;
            }
            usleep(200_000);
        }

        return false;
    };
    // The test's own push must not wait for the commit of the test's database transaction.
    config(['queue.connections.redis.after_commit' => false]);
    $push = static fn (string $label): mixed => Illuminate\Support\Facades\Queue::connection('redis')
        ->pushOn($queue, new Tests\Support\Redis\QueuesAnotherJob($file, $label, $queue));

    // The REAL Horizon supervisor with one worker. A Laravel worker ENDS ITSELF when it loses
    // Redis, and counts on its supervisor to start a new one; the supervisor is the
    // long-lived process, and it talks to Redis with pipelines in every round.
    $worker = new Process(['php', 'artisan', 'horizon:supervisor', $queue, 'redis', '--queue='.$queue, '--max-processes=1', '--min-processes=1', '--sleep=1', '--tries=3'], base_path(), [
        'QUEUE_CONNECTION' => 'redis', 'REDIS_DURABLE_URL' => '', 'REDIS_DURABLE_HOST' => '127.0.0.1', 'REDIS_DURABLE_PORT' => (string) $port,
        'REDIS_QUEUE_RETRY_AFTER' => '5', 'HORIZON_PREFIX' => 'na-test-horizon-'.$queue.':',
    ], timeout: 180);
    $worker->start();

    try {
        // 1. The cache is there: the job runs and queues its second job, which runs too.
        $push('first');
        expect($waitFor(static fn (): bool => str_contains($lines(), 'first leaf-ran'), 30))->toBeTrue('Horizon did not work with the cache up: '.$lines().$worker->getErrorOutput().$worker->getOutput());

        // 2. The cache is away for a few seconds.
        stopForwarder($forwarder, $port);
        sleep(4);
        $forwarder = $start();

        // 3. The cache is back. Nobody restarts Horizon. Three jobs, one after the other.
        foreach (['second', 'third', 'fourth'] as $label) {
            $push($label);
            expect($waitFor(static fn (): bool => str_contains($lines(), $label.' leaf-ran'), 40))->toBeTrue("after the cache came back, job '{$label}' could not queue its second job. The worker's notes:\n".$lines());
        }

        expect($worker->isRunning())->toBeTrue()
            ->and($lines())->not->toContain('COULD-NOT-QUEUE');
    } finally {
        fwrite(STDERR, "\nWORKER NOTES\n".$lines()."\nOUT\n".$worker->getOutput().$worker->getErrorOutput());
        $worker->stop(5);
        $forwarder->stop(0);
        @unlink($file);
        config(['database.redis.durable' => $original]);
    }
});

it('a WEB WORKER (Octane) queues the Telegram webhook again by itself after the queue cache was away: the real server, not restarted', function (): void {
    // A real bot with its webhook key and secret, as the Telegram tests make it.
    config(['telegram.api_base' => 'http://mock-telegram:8081', 'telegram.webhook_base' => 'https://dev.fixture.example']);
    app()->forgetInstance(App\Domain\Telegram\Api\TelegramBotApi::class);
    app()->forgetInstance(App\Domain\Telegram\Api\TelegramApi::class);
    Illuminate\Support\Facades\Http::delete('http://mock-telegram:8081/_recorded');

    $tenant = createTenant();
    activateTenant($tenant);
    bindTenant($tenant);
    $registered = app(App\Domain\Telegram\Bots\BotProvisioner::class)->register('8144038607:FAKECREDrenewrenewrenewrenewrenew0', 'business');
    $key = basename((string) parse_url($registered['webhook_url'], PHP_URL_PATH));
    $secret = '';
    foreach (Illuminate\Support\Facades\Http::get('http://mock-telegram:8081/_recorded')->json('calls') as $call) {
        if ($call['method'] === 'setWebhook') {
            $secret = (string) $call['params']['secret_token'];
        }
    }
    expect($key)->not->toBe('')->and($secret)->not->toBe('');
    commitFixtures();

    $original = config('database.redis.durable');
    [$start, $port, $cutFile] = redisForwarder('durable');
    $forwarder = $start();
    $httpPort = freePort();
    $adminPort = freePort();
    $queueKey = 'queues:telegram-in';
    $queued = static fn (): int => (int) Redis::connection('durable')->llen($queueKey);
    $before = $queued();

    $server = new Process(['php', 'artisan', 'octane:start', '--server=frankenphp', '--host=127.0.0.1', '--port='.$httpPort, '--admin-port='.$adminPort, '--workers=1', '--max-requests=100000'], base_path(), [
        'QUEUE_CONNECTION' => 'redis', 'REDIS_DURABLE_URL' => '', 'REDIS_DURABLE_HOST' => '127.0.0.1', 'REDIS_DURABLE_PORT' => (string) $port,
        'OCTANE_STATE_FILE' => sys_get_temp_dir().'/octane-renew-'.$httpPort.'.json', 'APP_URL' => 'http://127.0.0.1:'.$httpPort,
        'TELEGRAM_API_BASE' => 'http://mock-telegram:8081',
        // SEC-06 refuses plain HTTP. The test is the "proxy" in front of this server, on
        // the same machine, and says the outer connection was encrypted.
        'TRUSTED_PROXIES' => '127.0.0.1',
    ], timeout: 240);
    $server->start();

    $update = 0;
    $post = static function (int $patience = 10) use ($httpPort, $key, $secret, &$update): int {
        $update++;

        try {
            return Illuminate\Support\Facades\Http::timeout($patience)->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => $secret, 'X-Forwarded-Proto' => 'https'])
                ->post("http://127.0.0.1:{$httpPort}/api/webhooks/telegram/{$key}", [
                    'update_id' => $update,
                    'message' => ['message_id' => $update, 'date' => 1_754_000_000, 'chat' => ['id' => 900_000_779, 'type' => 'private'],
                        'from' => ['id' => 900_000_779, 'first_name' => 'Fixture'], 'text' => '[FIXTURE] renew '.$update],
                ])->status();
        } catch (Throwable) {
            return 0;
        }
    };

    try {
        // 1. The server is up and the cache is there: the webhook is accepted and its job is queued.
        $up = false;
        for ($i = 0; $i < 60 && ! $up; $i++) {
            usleep(500_000);
            $up = $post() === 202;
        }
        expect($up)->toBeTrue('the Octane server did not answer 202: '.$server->getOutput().$server->getErrorOutput())
            ->and($queued())->toBeGreaterThan($before);
        $pid = $server->getPid();

        // 2. The queue cache is away: the webhook cannot be accepted, and says so.
        stopForwarder($forwarder, $port);
        $away = [$post(), $post()];
        expect($away)->not->toContain(202);

        // 3. The cache is back. Nobody restarts the server. Ten webhooks, one after the other.
        $forwarder = $start();
        $back = [];
        for ($i = 0; $i < 10; $i++) {
            $atStart = $queued();
            $status = $post();
            $back[] = $status.($queued() > $atStart ? '+job' : '');
        }
        fwrite(STDERR, "\nWEBHOOK ANSWERS while away: ".implode(' ', $away).' | after the cache came back: '.implode(' ', $back)."\n");

        // At most the first two may still fail (each of the two connections learns of the
        // break at its first use); from the third on every webhook is accepted and queued.
        expect(array_slice($back, 2))->each->toBe('202+job');
        expect($server->isRunning())->toBeTrue()->and($server->getPid())->toBe($pid);

        // 4. THE QUIET WORKER: the cache goes away and comes back while NO request arrives.
        // The server cannot know of the break. The FIRST webhook after it must be accepted,
        // and exactly ONE job must be in the queue for it.
        sleep(1);
        stopForwarder($forwarder, $port);
        sleep(3);
        $forwarder = $start();
        $atStart = $queued();
        $first = $post();
        fwrite(STDERR, "FIRST WEBHOOK after a break that the idle server did not see: {$first}, jobs added: ".($queued() - $atStart)."\n");

        expect($first)->toBe(202, 'the first webhook after a quiet break was refused')
            ->and($queued() - $atStart)->toBe(1)
            ->and($server->getPid())->toBe($pid);

        // 5. THE SILENT BREAK: the server's connections to the cache stay open and nothing
        // ever answers on them. A web worker must not hang on that for a minute: it gives
        // up after its read time limit, takes new connections, and accepts the webhook.
        sleep(3);
        touch($cutFile.'.deaf');
        usleep(400_000);
        unlink($cutFile.'.deaf');
        $atStart = $queued();
        $began = hrtime(true);
        $silent = $post(patience: 45);
        $seconds = (hrtime(true) - $began) / 1e9;
        fwrite(STDERR, sprintf("WEBHOOK after a SILENT break: %d after %.1f s, jobs added: %d\n", $silent, $seconds, $queued() - $atStart));

        // Two connections learn of it one after the other (the queue's and Horizon's), each
        // by a PING that waits 1 second at most.
        expect($silent)->toBe(202, 'the webhook after a silent break was not accepted')
            ->and($seconds)->toBeLessThan(4.0, 'a web worker waited too long on a connection that never answers')
            ->and($queued() - $atStart)->toBe(1);
    } finally {
        @unlink($cutFile.'.deaf');
        $server->stop(10);
        $forwarder->stop(0);
        Redis::connection('durable')->del($queueKey, $queueKey.':notify');
        config(['database.redis.durable' => $original]);
        cleanupTenants([$tenant->identifier()]);
    }
});

/*
| The quiet period (rule 1), with the clock given from outside.
*/

it('after a QUIET period the first call works although the connection broke WITHOUT a word — and is carried out once', function (string $how): void {
    $original = config('database.redis.durable');
    [$start, $port, $cutFile] = redisForwarder('durable');
    $forwarder = $start();
    $key = 'renew-probe:'.bin2hex(random_bytes(6));
    $second = 100.0;

    try {
        // A real command may wait 3 seconds for its answer here; the PING only 1.
        config(['database.redis.durable.read_timeout' => 3]);
        /** @var App\Support\Redis\RenewingPhpRedisConnection $connection */
        $connection = connectionThrough('durable', $port);
        $connection->useClock(static function () use (&$second): float {
            return $second;
        });
        $call = static function () use ($connection, $how, $key): string {
            if ($how !== 'command') {
                return tryOn($connection, $how, $key);
            }

            try {
                $connection->incr($key);

                return 'ok';
            } catch (Throwable $e) {
                return $e->getMessage();
            }
        };

        expect($call())->toBe('ok');

        // The network breaks without telling the client: its connection stays open, and
        // nothing ever answers on it. A NEW connection would work.
        touch($cutFile.'.deaf');
        usleep(400_000);
        unlink($cutFile.'.deaf');

        // Three seconds without a good answer: the next call asks first, gets no answer,
        // takes a new client, and only then sends the caller's work — once.
        $second = 103.0;

        $began = hrtime(true);
        expect($call())->toBe('ok', "the first {$how} after a quiet, silent break failed");
        $waited = (hrtime(true) - $began) / 1e9;

        expect((int) $connection->get($key))->toBe(2, 'the call after the break was not carried out exactly once')
            ->and($waited)->toBeLessThan(2.0, 'the PING waited as long as a real command')
            // The new client gives a real command its full time again.
            ->and((float) $connection->client()->getOption(\Redis::OPT_READ_TIMEOUT))->toBe(3.0);

        $connection->del($key);
    } finally {
        @unlink($cutFile.'.deaf');
        $forwarder->stop(0);
        config(['database.redis.durable' => $original]);
        app()->forgetInstance('redis');
        Redis::clearResolvedInstance('redis');
    }
})->with(['pipeline', 'transaction', 'command']);

it('WATCH: a transaction is NOT run on a new client that does not hold the watch — it throws', function (): void {
    $original = config('database.redis.durable');
    [$start, $port] = redisForwarder('durable');
    $forwarder = $start();
    $key = 'renew-probe:'.bin2hex(random_bytes(6));
    $second = 100.0;

    try {
        /** @var App\Support\Redis\RenewingPhpRedisConnection $connection */
        $connection = connectionThrough('durable', $port);
        $connection->useClock(static function () use (&$second): float {
            return $second;
        });
        $connection->set($key, 0);
        $connection->watch($key);

        // The connection breaks: the server forgets the watch.
        stopForwarder($forwarder, $port);
        $forwarder = $start();
        $second = 103.0;

        $ran = false;
        $error = null;
        try {
            $connection->transaction(static function ($redis) use ($key, &$ran): void {
                $ran = true;
                $redis->incr($key);
            });
        } catch (Throwable $e) {
            $error = $e;
        }

        expect($error)->toBeInstanceOf(RedisException::class)
            ->and($ran)->toBeFalse('the transaction ran without its watch')
            ->and((int) $connection->get($key))->toBe(0);

        // The refusal ends the watch: an ordinary transaction works again.
        expect(tryOn($connection, 'transaction', $key))->toBe('ok');

        $connection->del($key);
    } finally {
        $forwarder->stop(0);
        config(['database.redis.durable' => $original]);
        app()->forgetInstance('redis');
        Redis::clearResolvedInstance('redis');
    }
});

it('no wait of a worker is longer than the read time limit of its Redis connection (a blocking pop would be cut)', function (): void {
    $readTimeout = (float) config('database.redis.durable.read_timeout');
    $blockFor = config('queue.connections.redis.block_for');

    expect((float) config('database.redis.durable.timeout'))->toBeGreaterThan(0.0)->toBeLessThanOrEqual(5.0)
        ->and($readTimeout)->toBeGreaterThan(0.0)->toBeLessThanOrEqual(10.0)
        ->and((float) config('database.redis.volatile.read_timeout'))->toBeGreaterThan(0.0)
        ->and((float) config('database.redis.default.read_timeout'))->toBeGreaterThan(0.0)
        // Horizon's own connection is a copy of `durable`.
        ->and((float) config('database.redis.horizon.read_timeout'))->toBe($readTimeout);

    // The queue does not use a blocking pop today (block_for is null). If somebody sets
    // one, it must stay under the read time limit, or every idle worker would be cut.
    expect($blockFor === null || (float) $blockFor < $readTimeout)->toBeTrue('block_for is not under the read time limit of the durable connection');

    // And nothing in the application waits on Redis in a blocking command.
    $blocking = [];
    foreach (Symfony\Component\Finder\Finder::create()->files()->in(app_path())->name('*.php') as $file) {
        if (preg_match('/->(blpop|brpop|bzpopmin|bzpopmax|blmove|brpoplpush|subscribe|psubscribe|xread)\(/i', $file->getContents()) === 1) {
            $blocking[] = $file->getRelativePathname();
        }
    }
    expect($blocking)->toBe([]);
});

it('the short time limit is for the PING only: after it a real command has its full time again', function (): void {
    $original = config('database.redis.durable');
    [$start, $port] = redisForwarder('durable');
    $forwarder = $start();
    $second = 100.0;

    try {
        config(['database.redis.durable.read_timeout' => 3]);
        /** @var App\Support\Redis\RenewingPhpRedisConnection $connection */
        $connection = connectionThrough('durable', $port);
        $connection->useClock(static function () use (&$second): float {
            return $second;
        });
        $client = $connection->client();

        // A quiet period, a healthy server: the PING is answered.
        $second = 103.0;
        $connection->get('renew-probe:none');

        expect($connection->client())->toBe($client, 'a healthy client was thrown away')
            ->and((float) $client->getOption(\Redis::OPT_READ_TIMEOUT))->toBe(3.0, 'the PING left its short time limit on the client');
    } finally {
        $forwarder->stop(0);
        config(['database.redis.durable' => $original]);
        app()->forgetInstance('redis');
        Redis::clearResolvedInstance('redis');
    }
});
