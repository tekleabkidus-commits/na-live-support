<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;

/*
|--------------------------------------------------------------------------
| The company of the database session on a REAL web worker (Doc 01 T-05, R-01, EC-01; N-01)
|--------------------------------------------------------------------------
|
| Octane serves each request with a CLONE of the application, on a database connection that
| lives on. Neither can be seen in the test process, where one application serves everything.
| So these tests start FrankenPHP with one worker (tests/Support/Database/octane-worker.php).
*/

/**
 * @param  Closure(Closure(string, array<string, string>=): array<string, mixed>, string, string): void  $scenes
 * @param  array<string, string>  $env
 */
function onARealWebWorker(Closure $scenes, array $env = [], int $patience = 20): void
{
    [$a, $b] = [createTenant()->identifier(), createTenant()->identifier()];
    commitFixtures();

    $port = random_int(30000, 32000);
    $script = base_path('tests/Support/Database/octane-worker.php');
    $db = config('database.connections.pgsql');
    $server = new Process(['frankenphp', 'php-server', '--listen', '127.0.0.1:'.$port, '--root', dirname($script), '--worker', $script.',1'], base_path(), [
        'APP_ENV' => 'testing', 'APP_KEY' => (string) config('app.key'), 'DB_DATABASE' => (string) $db['database'], 'LOG_CHANNEL' => 'stderr',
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
        expect($first)->not->toBeNull('the web worker did not answer: '.mb_substr($server->getErrorOutput(), -1500));
        $scenes($ask, $a, $b);
        expect($ask('nobody')['process'])->toBe($first['process'], 'another process answered: the tests need one worker');
    } finally {
        $server->stop(5);
        cleanupTenants([$a, $b]);
    }
}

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
    onARealWebWorker(function (Closure $ask, string $a) use ($scene): void {
        // What the visitor gets of such a request is not the question here.
        rescue(fn () => $ask($scene, ['a' => $a]), report: false);

        $nobody = $ask('nobody');
        expect($nobody['context'])->toBeNull()
            ->and($nobody['session'])->toBe('')
            ->and($nobody['read'])->toBe(['rows' => [], 'error' => '22P02']);
    });
})->with(['fails-before-the-first-piece', 'fails-after-the-first-piece', 'fails-after-the-answer']);

it('T-05: the clean-up at the start of a request opens no connection of its own', function (): void {
    $connection = Illuminate\Support\Facades\DB::connection('pgsql');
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
    $port = random_int(32001, 34000);
    $cutFile = sys_get_temp_dir().'/web-cache-'.$port;
    $cache = config('database.redis.volatile');
    $forwarder = new Process([PHP_BINARY, base_path('tests/Support/Network/tcp-relay.php'), (string) $port, (string) $cache['host'], (string) $cache['port'], $cutFile]);
    $forwarder->setTimeout(120)->start();
    $forwarder->waitUntil(static fn (string $type, string $said): bool => str_contains($said, 'listening'));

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
