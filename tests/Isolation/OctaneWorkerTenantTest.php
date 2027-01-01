<?php

declare(strict_types=1);

use App\Support\Tenancy\RlsSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\Network\DeadLine;

/*
|--------------------------------------------------------------------------
| The company of the database session on a REAL web worker (Doc 01 T-05, R-01, EC-01; N-01)
|--------------------------------------------------------------------------
|
| Octane serves each request with a CLONE of the application, on a database connection that
| lives on. Neither can be seen in the test process, where one application serves everything.
| So these tests start FrankenPHP with one worker (tests/Support/Database/octane-worker.php).
*/

/** The name of the workers' database sessions, in pg_stat_activity. */
const WEB_WORKER_SESSIONS = 'fixture-web-worker';

/**
 * @param  Closure(Closure(string, array<string, string>=): array<string, mixed>, string, string): void  $scenes
 * @param  array<string, string>  $env
 */
function onARealWebWorker(Closure $scenes, array $env = [], int $patience = 20, int $workers = 1): void
{
    [$a, $b] = [createTenant()->identifier(), createTenant()->identifier()];
    commitFixtures();

    $port = random_int(30000, 32000);
    $script = base_path('tests/Support/Database/octane-worker.php');
    $db = config('database.connections.pgsql');
    // Into a file: nobody reads here while the test runs, and a full pipe would hold the workers up.
    $log = (string) tempnam(sys_get_temp_dir(), 'web-worker-');
    $server = new Process(['sh', '-c', 'exec "$@" > "$0" 2>&1', $log, 'frankenphp', 'php-server', '--listen', '127.0.0.1:'.$port, '--root', dirname($script), '--worker', $script.','.$workers], base_path(), [
        'APP_ENV' => 'testing', 'APP_KEY' => (string) config('app.key'), 'DB_DATABASE' => (string) $db['database'], 'LOG_CHANNEL' => 'stderr', 'PGAPPNAME' => WEB_WORKER_SESSIONS,
        // SEC-06 refuses plain HTTP: the test stands for the proxy in front, on the same machine.
        'TRUSTED_PROXIES' => '127.0.0.1',
    ] + $env, timeout: 120);
    $server->start();

    $ask = static fn (string $scene, array $query = []): array => (array) Http::timeout($patience)
        ->withHeaders(['X-Forwarded-Proto' => 'https'])->get("http://127.0.0.1:{$port}/octane-worker.php/scene/{$scene}", $query)->throw()->json();
    try {
        $first = null;
        for ($i = 0; $i < 60 && $first === null; $i++) {
            usleep(250_000);
            $first = rescue(fn () => $ask('nobody'), null, false);
        }
        if ($first === null) {
            throw new RuntimeException('the web worker did not answer: '.file_get_contents($log)); // whole: an expectation cuts its text
        }
        $scenes($ask, $a, $b, $port);
        expect($workers > 1 || $ask('nobody')['process'] === $first['process'])->toBeTrue('another process answered: the tests need one worker');
    } finally {
        $server->stop(5);
        unlink($log);
        cleanupTenants([$a, $b]);
    }
}

/**
 * Its port lies below the range from which Linux takes ports for outgoing connections (32768 and up), and a forwarder
 * that does not listen is a red test at once: the worker would wait for whoever has the port.
 *
 * @param  array<string, mixed>  $server  the settings of the real server behind it
 * @return array{0: Process, 1: int, 2: string} the forwarder, its port, its cut file
 */
function aForwarderFor(array $server, ?int $port = null): array
{
    $port ??= random_int(12000, 19999);
    $cutFile = sys_get_temp_dir().'/web-forwarder-'.$port;
    $forwarder = new Process([PHP_BINARY, base_path('tests/Support/Network/tcp-relay.php'), (string) $port, (string) $server['host'], (string) $server['port'], $cutFile]);
    $forwarder->setTimeout(120)->start();
    if (! $forwarder->waitUntil(static fn (string $type, string $said): bool => str_contains($said, 'listening'))) {
        throw new RuntimeException("the forwarder on port {$port} did not start: ".$forwarder->getErrorOutput());
    }

    return [$forwarder, $port, $cutFile];
}

it('a forwarder whose port is taken is told at once', function (): void {
    $taken = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($taken, false), ':'), 1);

    expect(static fn () => aForwarderFor(config('database.connections.pgsql'), $port))->toThrow(RuntimeException::class, 'Address already in use');
});

it('T-05: a web request whose database connection is cut goes on with its own company', function (): void {
    onARealWebWorker(function (Closure $ask, string $a, string $b): void {
        $own = static fn (string $tenant): array => ['rows' => [$tenant], 'error' => null];

        $cut = $ask('cut', ['a' => $a]);
        expect($cut['before'])->toBe($own($a))->and($cut['after'])->toBe($own($a))->and($cut['again'])->toBe($own($a));

        expect($ask('cut-in-a-transaction', ['a' => $a, 'b' => $b])['after'])->toBe($own($b));

        // The next request, for the other company, is not touched by it.
        expect($ask('cut', ['a' => $b])['after'])->toBe($own($b));
    });
});

it('N-01: on one web worker no request hands its company to the next, and the connection does not collect questions', function (): void {
    onARealWebWorker(function (Closure $ask, string $a, string $b): void {
        for ($i = 0; $i < 5; $i++) {
            expect($ask('rollback', ['a' => $a, 'b' => $b])['after'])->toBe(['rows' => [$b], 'error' => null]);
            $ask($i % 2 === 0 ? 'commit-and-end' : 'cut-and-end', ['a' => $a]);

            $nobody = $ask('nobody');
            expect($nobody['context'])->toBeNull()
                ->and($nobody['session'])->toBe('')
                ->and($nobody['read'])->toBe(['rows' => [], 'error' => '22P02'])
                ->and($nobody['questions_before_a_query'])->toBe(1)
                ->and($nobody['questions_before_a_transaction'])->toBe(1);
        }
    });
});

it('N-01: a request that fails while its answer is written, or after it, hands its company to nobody', function (string $scene): void {
    onARealWebWorker(function (Closure $ask, string $a, string $b) use ($scene): void {
        // What the visitor gets of such a request is not the question here.
        rescue(fn () => $ask($scene, ['a' => $a]), report: false);

        $nobody = $ask('nobody');
        expect($nobody['context'])->toBeNull()
            ->and($nobody['session'])->toBe('')
            // Refused, no rows. Its session was given up, and a new one has never named a company: "unrecognized
            // configuration parameter", where an emptied session says 22P02.
            ->and($nobody['read'])->toBe(['rows' => [], 'error' => '42704']);
        // The next company in the same worker sees itself and nobody else.
        expect($ask('reads', ['a' => $b]))->toMatchArray(['rows' => [$b], 'error' => null, 'worker' => $nobody['worker']]);
    });
})->with(['fails-before-the-first-piece', 'fails-after-the-first-piece', 'fails-after-the-answer']);

it('N-01: a session that did name a company is never taken for one that names nobody', function (string $scene): void {
    onARealWebWorker(function (Closure $ask, string $a, string $b) use ($scene): void {
        $ask('nobody'); // the session is open, and clean
        rescue(fn () => $ask($scene, ['a' => $a, 'b' => $b]), report: false);

        // Refused in every case: never rows, and never an empty answer without an error.
        $nobody = $ask('nobody');
        expect($nobody['context'])->toBeNull()
            ->and($nobody['session'])->toBe('')
            ->and($nobody['read']['rows'])->toBe([])
            ->and($nobody['read']['error'])->toBeIn(['22P02', '42704']);
        expect($ask('reads', ['a' => $b]))->toMatchArray(['rows' => [$b], 'error' => null, 'worker' => $nobody['worker']]);
    });
})->with(['taken-back', 'nested-and-taken-back', 'emptied-and-taken-back', 'job-after-the-answer', 'taken-back-and-fails']);

it('T-05: a transaction that a request left open ends with it: the next one works, and nothing of the old one is done late', function (string $company): void {
    onARealWebWorker(function (Closure $ask, string $a, string $b) use ($company): void {
        $ask('left-open', ['a' => $company === '' ? '' : $a]);

        expect($ask('commits', ['a' => $b]))->toMatchArray(['rows' => [$b], 'error' => null, 'late' => 0]);
    });
})->with(['nobody named' => [''], 'a company named' => ['a']]);

it('T-05: the clean-up at the start of a request opens no connection of its own', function (): void {
    $connection = DB::connection('pgsql');
    $session = $connection->getRawPdo();
    $opened = 0;
    $connection->setPdo(static function () use (&$opened, $session): PDO {
        $opened++;

        return $session;
    });
    try {
        event(new Laravel\Octane\Events\RequestReceived(app(), app(), Illuminate\Http\Request::create('/')));
        $atTheStart = $opened;
    } finally {
        $connection->setPdo($session);
    }

    expect($atTheStart)->toBe(0);
});

it('ADR 0043: a web request does not wait longer than its own time for a cache that says nothing; a queue worker keeps the full minute', function (string $newOnesAnswer, float $atMost): void {
    [$forwarder, $port, $cutFile] = aForwarderFor(config('database.redis.volatile'));

    try {
        onARealWebWorker(function (Closure $ask) use ($cutFile, $atMost): void {
            $scene = rescue(fn () => $ask('silent-cache'), null, false);
            @unlink($cutFile.'.deaf');

            expect($scene)->not->toBeNull('the request got no answer in 45 seconds')
                ->and($scene['answered'])->toBeTrue()
                ->and($scene['error'])->toBe(RedisException::class)
                ->and($scene['seconds'])->toBeGreaterThan(10.0)->toBeLessThan($atMost);
        }, ['REDIS_VOLATILE_URL' => '', 'REDIS_VOLATILE_HOST' => '127.0.0.1', 'REDIS_VOLATILE_PORT' => (string) $port, 'FIXTURE_CUT_FILE' => $cutFile, 'FIXTURE_NEW_ONES_ANSWER' => $newOnesAnswer], patience: 45);
    } finally {
        $forwarder->stop(0);
        foreach (glob($cutFile.'*') ?: [] as $file) {
            unlink($file);
        }
    }

    // This process is a console program, as every queue worker, the relay and the scheduler are.
    foreach (['volatile', 'durable', 'horizon'] as $name) {
        expect(Illuminate\Support\Facades\Redis::connection($name)->client()->getOption(Redis::OPT_READ_TIMEOUT))->toEqual(60.0);
    }
})->with([
    'one connection is silent: one wait' => ['yes', 18.0],
    'the whole cache is silent: the new connection waits as well' => ['no', 30.0],
]);

it('the fixture itself: a web worker that writes much into its log is not held up', function (): void {
    onARealWebWorker(function (Closure $ask): void {
        expect($ask('talks'))->toHaveKey('worker');
    }, patience: 10);
});

it('T-05: the page that says "the web server answers" does not wait for a database that says nothing, on any worker', function (string $lastScene): void {
    [$forwarder, $port, $cutFile] = aForwarderFor(config('database.connections.pgsql'));

    try {
        onARealWebWorker(function (Closure $ask, string $a, string $b, int $web) use ($cutFile, $lastScene): void {
            $url = "http://127.0.0.1:{$web}/octane-worker.php";
            $all = static fn (string $path, int $times): array => Http::pool(static fn ($pool) => array_map(
                static fn (int $i) => $pool->as((string) $i)->timeout(8)->withHeaders(['X-Forwarded-Proto' => 'https'])->get($url.$path), range(1, $times)));
            // Every worker has an open database session, and its last request ended like this.
            $met = [];
            for ($round = 0; $round < 20 && count($met) < 3; $round++) {
                foreach ($all('/scene/slow-hello', 6) as $answer) {
                    $met[$answer->json('worker')] = true;
                }
            }
            expect($met)->toHaveCount(3);
            $all('/scene/'.$lastScene.'?a='.$a, 24);
            // The answer is out before the clean-up at the end of a request has asked the database. Until then the last
            // query of that session is COMMIT; a request that failed has no clean-up.
            for ($busy = 1, $i = 0; $busy > 0 && $i < 200; $i++) {
                usleep(50_000);
                $busy = (int) DB::connection('pgsql')->scalar("SELECT count(*) FROM pg_stat_activity WHERE application_name = ?
                    AND (state <> 'idle' OR query ILIKE 'commit%' OR state_change > clock_timestamp() - interval '200 ms')", [WEB_WORKER_SESSIONS]);
            }
            expect($busy)->toBe(0, 'a worker has not ended its last request');

            touch($cutFile.'.deaf');
            usleep(300_000);
            $slowest = 0.0;
            for ($i = 0; $i < 12; $i++) {
                $began = hrtime(true);
                expect(Http::timeout(8)->withHeaders(['X-Forwarded-Proto' => 'https'])->get($url.'/up')->status())->toBe(200);
                $slowest = max($slowest, (hrtime(true) - $began) / 1e9);
            }
            unlink($cutFile.'.deaf');
            expect($slowest)->toBeLessThan(2.0);
        }, ['DB_HOST' => '127.0.0.1', 'DB_PORT' => (string) $port], workers: 3);
    } finally {
        $forwarder->stop(0);
        foreach (glob($cutFile.'*') ?: [] as $file) {
            unlink($file);
        }
    }
})->with(['a good end' => ['commit-and-end'], 'no end: it failed after its first piece' => ['fails-after-the-first-piece']]);

it('ADR 0052: a web worker whose line to the database dies is free again, and the next page has its own company', function (string $meets): void {
    DeadLine::say('clean');

    try {
        onARealWebWorker(function (Closure $ask, string $a, string $b, int $web) use ($meets): void {
            $page = static fn (string $path): Process => new Process(['curl', '-s', '-o', '/dev/null', '-m', '30', '-H', 'X-Forwarded-Proto: https', '-w', '%{http_code} %{time_total}', "http://127.0.0.1:{$web}/octane-worker.php{$path}"]);
            if ($meets === 'a question that waits') {
                $first = $page('/scene/waits?a='.$a);
                $first->start();
                sleep(2); // the question is with the server
                DeadLine::say('die');
            } else {
                $ask('left-open', ['a' => $a]);
                DeadLine::say('die');
                $first = $page('/up');
                $first->start();
            }
            $first->wait();
            [$status, $seconds] = explode(' ', $first->getOutput());

            expect((int) $status)->toBe($meets === 'a question that waits' ? 500 : 200)
                ->and((float) $seconds)->toBeLessThan(12.0)
                ->and($ask('reads', ['a' => $b])['rows'])->toBe([$b])
                ->and($ask('nobody')['session'])->toBe('');
        }, DeadLine::SHORT);
    } finally {
        DeadLine::say('clean');
    }
})->with(['a question that waits', 'the end of a transaction that was left open']);

it('T-05, the limit of it: with a transaction left open, the next request waits for as long as the database says nothing, once', function (): void {
    [$forwarder, $port, $cutFile] = aForwarderFor(config('database.connections.pgsql'));

    try {
        onARealWebWorker(function (Closure $ask, string $a, string $b, int $web) use ($cutFile): void {
            $up = static function () use ($web): float {
                $began = hrtime(true);
                expect(Http::timeout(60)->withHeaders(['X-Forwarded-Proto' => 'https'])->get("http://127.0.0.1:{$web}/octane-worker.php/up")->status())->toBe(200);

                return (hrtime(true) - $began) / 1e9;
            };
            $ask('left-open', ['a' => $a]);
            touch($cutFile.'.hold');
            usleep(300_000);
            $speaksAgain = new Process(['sh', '-c', 'sleep 4; rm -f "$0"', $cutFile.'.hold']);
            $speaksAgain->start();
            // To drop a connection with an open transaction, PHP sends ROLLBACK and waits for the answer.
            expect($up())->toBeGreaterThan(3.0)->toBeLessThan(15.0);
            $speaksAgain->wait();

            touch($cutFile.'.hold');
            usleep(300_000);
            expect($up())->toBeLessThan(2.0); // it was given up: nobody waits for it again
            unlink($cutFile.'.hold');
        }, ['DB_HOST' => '127.0.0.1', 'DB_PORT' => (string) $port]);
    } finally {
        $forwarder->stop(0);
        foreach (glob($cutFile.'*') ?: [] as $file) {
            unlink($file);
        }
    }
});

it('N-01: only RlsSession writes the company of a session, so it knows which session may name one', function (): void {
    $writers = [];
    foreach (Illuminate\Support\Facades\File::allFiles(app_path()) as $file) {
        if (preg_match('/(set_config\(\s*[\'"]+|\bSET\s+(SESSION\s+|LOCAL\s+)?)app\.tenant_id/i', $file->getContents()) === 1) {
            $writers[] = $file->getRelativePathname();
        }
    }

    // MessagesRetention: on the connection of the migrator, which the web never opens; nobody's id.
    // AuditRetention (Doc 17): the same connection, and only inside one transaction (the `true`).
    sort($writers);
    expect($writers)->toBe(['Domain/Audit/Retention/AuditRetention.php', 'Domain/Conversations/Retention/MessagesRetention.php'])
        ->and(substr_count((string) file_get_contents(app_path('Domain/Audit/Retention/AuditRetention.php')), "\$db->statement(\"SELECT set_config('app.tenant_id', ?, true)\""))->toBe(3)
        ->and(file_get_contents(app_path('Domain/Audit/Retention/AuditRetention.php')))->toContain("OWNER = 'pgsql_migrator'")
        ->and(file_get_contents(app_path('Support/Tenancy/RlsSession.php')))->toContain("sprintf(\"SELECT set_config('%s', ?, false)\", self::VARIABLE)");
});

it('N-01: a session that was emptied inside a transaction still counts as one that may name a company', function (): void {
    $connection = DB::connection('pgsql');
    $connection->rollBack(0); // the test's own transaction
    $rls = app(RlsSession::class);

    $rls->clear();
    expect($rls->mayName($connection))->toBeFalse();

    $rls->set((string) Str::uuid7());
    expect($rls->mayName($connection))->toBeTrue();

    $connection->beginTransaction();
    $rls->clear();
    expect($rls->mayName($connection))->toBeTrue(); // the transaction can still be taken back
    $connection->rollBack();
    expect($rls->mayName($connection))->toBeTrue();

    $rls->clear();
    expect($rls->mayName($connection))->toBeFalse();
});
