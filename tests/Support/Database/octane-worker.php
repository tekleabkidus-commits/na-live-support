<?php

declare(strict_types=1);

/*
| A real web worker for tests/Isolation/OctaneWorkerTenantTest.php: FrankenPHP runs this file in
| worker mode, and Octane's own Worker answers the requests. It is vendor/laravel/octane/bin/
| frankenphp-worker.php with test routes added; the application code has none of them.
|
|   frankenphp php-server --listen 127.0.0.1:<port> --root tests/Support/Database --worker <this file>,1
*/

use App\Support\Tenancy\ResolutionSource;
use App\Support\Tenancy\RlsSession;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Octane\ApplicationFactory;
use Laravel\Octane\FrankenPhp\FrankenPhpClient;
use Laravel\Octane\RequestContext;
use Laravel\Octane\Worker;

$_ENV['APP_RUNNING_IN_CONSOLE'] = false;
$basePath = dirname(__DIR__, 3);
require_once $basePath.'/vendor/autoload.php';

$worker = new Worker(new ApplicationFactory($basePath), $client = new FrankenPhpClient);
$worker->boot();

$bind = static function (string $tenantId): void {
    $context = app(TenantContext::class);
    $context->clear();
    $context->bind($tenantId, ResolutionSource::StaffSession);
    app(RlsSession::class)->set($tenantId);
};
/** What a plain read of the tenants table sees now: row level security is the judge. */
$read = static function (): array {
    try {
        return ['rows' => DB::connection('pgsql')->table('tenants')->orderBy('id')->pluck('id')->all(), 'error' => null];
    } catch (Throwable $e) {
        return ['rows' => [], 'error' => (string) $e->getCode()];
    }
};
/** Ends this worker's own database connection from another one. */
$cut = static function (): void {
    $pid = DB::connection('pgsql')->scalar('SELECT pg_backend_pid()');
    config(['database.connections.pgsql_second' => config('database.connections.pgsql')]);
    DB::connection('pgsql_second')->scalar('SELECT pg_terminate_backend(?, 5000)', [$pid]);
    DB::purge('pgsql_second');
};

$scenes = [
    'cut' => static function (string $a) use ($bind, $read, $cut): array {
        $bind($a);
        $before = $read();
        $cut();

        return ['before' => $before, 'after' => $read(), 'again' => $read()];
    },
    'cut-in-a-transaction' => static function (string $a, string $b) use ($bind, $read, $cut): array {
        $bind($a);
        try {
            DB::connection('pgsql')->transaction(static function () use ($bind, $cut, $b): void {
                $bind($b);
                $cut();
                DB::connection('pgsql')->table('tenants')->count();
            });
        } catch (Throwable) {
        }

        return ['after' => $read()];
    },
    'rollback' => static function (string $a, string $b) use ($bind, $read): array {
        $bind($a);
        DB::connection('pgsql')->beginTransaction();
        $bind($b);
        DB::connection('pgsql')->rollBack();

        return ['after' => $read()];
    },
    // The company was named only inside something that was taken back, in these ways.
    'taken-back' => static function (string $a, string $b) use ($bind): array {
        $connection = DB::connection('pgsql');
        $connection->beginTransaction();
        $bind($a);
        $connection->rollBack();

        return [];
    },
    'nested-and-taken-back' => static function (string $a, string $b) use ($bind): array {
        $connection = DB::connection('pgsql');
        $connection->transaction(static function () use ($bind, $connection, $a, $b): void {
            $bind($a);
            $connection->beginTransaction();
            $bind($b);
            $connection->rollBack();
        });

        return [];
    },
    // Emptied inside a transaction that is taken back: the session names the company again.
    'emptied-and-taken-back' => static function (string $a) use ($bind): array {
        $connection = DB::connection('pgsql');
        $bind($a);
        $connection->beginTransaction();
        app(TenantContext::class)->clear();
        app(RlsSession::class)->clear($connection);
        $connection->rollBack();

        return [];
    },
    // A job that runs in the web worker when the answer is out, and leaves its company behind.
    'job-after-the-answer' => static function (string $a) use ($bind): array {
        dispatch(static function () use ($bind, $a): void {
            $bind($a);
        })->afterResponse();

        return [];
    },
    // The same, and the request has no end: the next one has to look after itself.
    'taken-back-and-fails' => static function (string $a) use ($bind): Symfony\Component\HttpFoundation\StreamedResponse {
        $connection = DB::connection('pgsql');
        $bind($a);
        $connection->beginTransaction();
        app(RlsSession::class)->clear($connection);
        $connection->rollBack();

        return response()->stream(static function (): never {
            echo 'the first piece';
            flush();
            throw new RuntimeException('fixture: the stream fails');
        });
    },
    // A transaction that nobody closes, with something to do after its commit, and broken by an error.
    'left-open' => static function (string $a) use ($bind): array {
        $connection = DB::connection('pgsql');
        if ($a !== '') {
            $bind($a);
        }
        $connection->beginTransaction();
        $GLOBALS['late'] = 0;
        DB::afterCommit(static function (): void {
            $GLOBALS['late']++;
        });
        rescue(static fn () => $connection->select('SELECT no_such_column'), report: false);

        return [];
    },
    'commits' => static function (string $a) use ($bind, $read): array {
        $bind($a);

        return DB::connection('pgsql')->transaction(static fn (): array => $read()) + ['late' => $GLOBALS['late']];
    },
    'reads' => static function (string $a) use ($bind, $read): array {
        $bind($a);

        return $read();
    },
    // The last write of the request stands in a transaction, and nothing is asked after it.
    'commit-and-end' => static function (string $a) use ($bind): array {
        DB::connection('pgsql')->transaction(static fn () => $bind($a));

        return [];
    },
    // A question whose answer never comes when the line dies meanwhile (ADR 0052).
    'waits' => static function (string $a) use ($bind): array {
        $bind($a);
        DB::connection('pgsql')->select('SELECT pg_sleep(60)');

        return [];
    },
    // The connection is gone when the clean-up at the end of the request wants to use it.
    'cut-and-end' => static function (string $a) use ($bind, $cut): array {
        $bind($a);
        $cut();

        return [];
    },
    // The answer is being written when it fails: Octane reports an error instead of the end of the request.
    'fails-before-the-first-piece' => static function (string $a) use ($bind): Symfony\Component\HttpFoundation\StreamedResponse {
        $bind($a);

        return response()->stream(static fn () => throw new RuntimeException('fixture: the stream fails'));
    },
    // The same, after its first piece has reached the visitor: the headers are gone by then.
    'fails-after-the-first-piece' => static function (string $a) use ($bind): Symfony\Component\HttpFoundation\StreamedResponse {
        $bind($a);

        return response()->stream(static function (): never {
            echo 'the first piece';
            flush();
            throw new RuntimeException('fixture: the stream fails');
        });
    },
    // The answer is out, and what the application does after it fails.
    'fails-after-the-answer' => static function (string $a) use ($bind): array {
        $bind($a);
        app()->terminating(static fn () => throw new RuntimeException('fixture: the work after the answer fails'));

        return [];
    },
    // The cache answers once and then never again, while the connection stays open: how long does the request wait?
    'silent-cache' => static function (): array {
        set_time_limit(30); // as Octane does for each worker (config/octane.php, max_execution_time)
        $cache = Illuminate\Support\Facades\Redis::connection('volatile');
        $answered = $cache->ping();
        touch((string) getenv('FIXTURE_CUT_FILE').'.deaf');
        usleep(300_000);
        if (getenv('FIXTURE_NEW_ONES_ANSWER') === 'yes') {
            unlink((string) getenv('FIXTURE_CUT_FILE').'.deaf'); // only the open connection is silent, for good
        }
        $began = hrtime(true);
        $error = null;
        try {
            $cache->get('fixture:silent');
        } catch (Throwable $e) {
            $error = $e::class;
        }

        return ['answered' => (bool) $answered, 'error' => $error, 'seconds' => (hrtime(true) - $began) / 1e9];
    },
    // Writes more into its log than a pipe that nobody reads can hold.
    'talks' => static function (): array {
        for ($i = 0; $i < 300; $i++) {
            Illuminate\Support\Facades\Log::error(str_repeat('fixture ', 128));
        }

        return [];
    },
    // Slow enough that several of them at once meet several workers.
    'slow-hello' => static function (): array {
        DB::connection('pgsql')->select('SELECT pg_sleep(0.2)');

        return [];
    },
    // A request that binds nobody: what did the one before it leave behind?
    'nobody' => static function () use ($read): array {
        $callbacks = static fn (string $name): int => count((array) (new ReflectionProperty(Illuminate\Database\Connection::class, $name))->getValue(DB::connection('pgsql')));

        return [
            'session' => DB::connection('pgsql')->scalar("SELECT coalesce(current_setting('app.tenant_id', true), '')"),
            'read' => $read(),
            'questions_before_a_query' => $callbacks('beforeExecutingCallbacks'),
            'questions_before_a_transaction' => $callbacks('beforeStartingTransaction'),
        ];
    },
];

$self = bin2hex(random_bytes(4)); // the workers are threads of one process
$worker->application()->make('router')->get('/scene/{name}', static function (Request $request, string $name) use ($scenes, $self): mixed {
    $before = ['process' => getmypid(), 'worker' => $self, 'context' => app(TenantContext::class)->tenantIdOrNull()];
    $answer = $scenes[$name]((string) $request->query('a'), (string) $request->query('b'));

    return is_array($answer) ? response()->json($before + $answer) : $answer;
});

$handle = static function () use ($worker, $client): void {
    [$request, $context] = $client->marshalRequest(new RequestContext);
    $worker->handle($request, $context);
};
while (frankenphp_handle_request($handle)) {
}
$worker->terminate();
