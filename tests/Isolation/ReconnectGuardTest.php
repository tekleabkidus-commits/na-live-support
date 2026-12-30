<?php

declare(strict_types=1);

use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

/*
|--------------------------------------------------------------------------
| The tenant of a database session, when the connection is made again
|--------------------------------------------------------------------------
|
| Doc 01 T-05 / R-01, N-01: a new connection starts without the tenant of the running
| work, and the application puts it back (TenancyServiceProvider, RlsSession). These
| tests take the database away from ONE application process and give it back, and row
| level security is the judge of what that process reads afterwards.
|
| The process is tests/Support/Database/reconnect-scene.php: its database sits behind
| the test's forwarder on a port of its own. The shared test database is never stopped.
| The process has a memory limit, and the test reads the peak it reports: a bound on
| memory, not on time.
|
*/

const SCENE_MEMORY_LIMIT_MB = 128;
const SCENE_PEAK_BOUND_MB = 64;

/** @return array{0: Process, 1: int} the forwarder in front of Postgres, and its port */
function postgresBehindAForwarder(?int $port = null): array
{
    $port ??= random_int(21000, 29000);
    $relay = new Process([PHP_BINARY, base_path('tests/Support/Network/tcp-relay.php'), (string) $port, (string) config('database.connections.pgsql.host'), (string) config('database.connections.pgsql.port')]);
    $relay->start();
    $relay->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'listening'));

    return [$relay, $port];
}

/**
 * Runs the scene; between its steps the test changes the forwarder.
 *
 * @param  array<string, Closure(): void>  $afterStep  what the test does after a step was reported
 * @return array{steps: array<string, array<string, mixed>>, exit: ?int, errors: list<array<string, mixed>>, stderr: string}
 */
function runReconnectScene(int $port, string $tenantA, string $tenantB, array $afterStep): array
{
    $input = new InputStream;
    $scene = new Process([PHP_BINARY, '-d', 'memory_limit='.SCENE_MEMORY_LIMIT_MB.'M', base_path('tests/Support/Database/reconnect-scene.php'), (string) $port, $tenantA, $tenantB]);
    $scene->setInput($input);
    $scene->setTimeout(120);
    $scene->start();

    $steps = [];
    $seen = 0;
    $said = '';
    while (true) {
        // Only whole lines; a line that is no step (a fatal error of PHP) ends the reading.
        $whole = explode("\n", $scene->getOutput());
        array_pop($whole);
        if (! isset($whole[$seen])) {
            if (! $scene->isRunning()) {
                break;
            }
            usleep(20_000);

            continue;
        }
        $step = json_decode($whole[$seen], true);
        $seen++;
        if (! is_array($step) || ! is_string($step['step'] ?? null)) {
            $said .= $whole[$seen - 1]."\n";

            continue;
        }
        $steps[$step['step']] = $step;
        ($afterStep[$step['step']] ?? static fn () => null)();
        $input->write("go\n");
    }
    $input->close();
    $scene->wait();

    $errors = [];
    foreach (explode("\n", $scene->getErrorOutput()) as $line) {
        $record = json_decode($line, true);
        if (is_array($record) && ($record['level_name'] ?? null) === 'ERROR') {
            $errors[] = $record;
        }
    }

    return ['steps' => $steps, 'exit' => $scene->getExitCode(), 'errors' => $errors, 'stderr' => mb_substr(trim($said).' '.$scene->getErrorOutput(), 0, 600)];
}

/** @return array{0: string, 1: string} two companies, committed */
function twoCommittedCompanies(): array
{
    $a = createTenant()->identifier();
    $b = createTenant()->identifier();
    commitFixtures();

    return [$a, $b];
}

it('N-01: after the database was away and came back, the SAME process reads only its own company, then only the next company, and nothing when nobody is bound', function (): void {
    [$tenantA, $tenantB] = twoCommittedCompanies();
    [$relay, $port] = postgresBehindAForwarder();

    try {
        $run = runReconnectScene($port, $tenantA, $tenantB, [
            'a-before' => static function () use (&$relay): void {
                $relay->stop(0);
            },
            'a-after-the-change' => static function () use (&$relay, $port): void {
                [$relay] = postgresBehindAForwarder($port);
            },
        ]);
        $steps = $run['steps'];

        expect($run['exit'])->toBe(0, 'the process did not end in the normal way: '.$run['stderr'])
            ->and(array_keys($steps))->toBe(['a-before', 'a-after-the-change', 'a-back', 'b', 'nobody']);

        // Company A is bound and the database is there.
        expect($steps['a-before']['rows'])->toBe([$tenantA])
            ->and($steps['a-before']['session'])->toBe($tenantA);

        // The database is away: ONE error with the real cause, a small fixed number of tries.
        expect($steps['a-after-the-change']['error'] ?? null)->toBe(Illuminate\Database\QueryException::class)
            ->and($steps['a-after-the-change']['previous'])->toBe(PDOException::class)
            ->and($steps['a-after-the-change']['prepared_connections'])->toBeLessThanOrEqual(2)
            // and a bind of its own in that time fails in the same plain way.
            ->and($steps['a-after-the-change']['bind'])->toBe(Illuminate\Database\QueryException::class);

        // The database is back: the same process, with no new bind, reads ONLY company A.
        expect($steps['a-back']['rows'] ?? null)->toBe([$tenantA], 'after the database came back the process did not read exactly its own company: '.json_encode($steps['a-back']))
            ->and($steps['a-back']['session'])->toBe($tenantA);

        // Then company B: only B. Then nobody: the read is refused.
        expect($steps['b']['rows'] ?? null)->toBe([$tenantB])
            ->and($steps['b']['session'])->toBe($tenantB)
            ->and($steps['nobody']['error'] ?? null)->toBe(Illuminate\Database\QueryException::class)
            ->and($steps['nobody']['message'])->toContain('22P02'); // the cleared value is no company: the policy refuses

        // Memory by a bound, not by time.
        expect(max(array_column($steps, 'peak_mb')))->toBeLessThan(SCENE_PEAK_BOUND_MB);

        // C-14: the failure is logged once, with the company and the trace.
        $away = array_values(array_filter($run['errors'], static fn (array $r): bool => ($r['extra']['tenant_id'] ?? null) === $tenantA));
        expect($away)->toHaveCount(1)
            ->and($away[0]['extra']['trace_id'] ?? '')->not->toBe('');
    } finally {
        $relay->stop(0);
        cleanupTenants([$tenantA, $tenantB]);
    }
});

it('a connection that was cut while the database is fine is made again with the same company: the next read sees only its own rows (T-05)', function (): void {
    [$tenantA, $tenantB] = twoCommittedCompanies();
    [$relay, $port] = postgresBehindAForwarder();

    try {
        $run = runReconnectScene($port, $tenantA, $tenantB, [
            // Cut and at once there again: the connection is gone, the database is not.
            'a-before' => static function () use (&$relay, $port): void {
                $relay->stop(0);
                [$relay] = postgresBehindAForwarder($port);
            },
        ]);
        $steps = $run['steps'];

        expect($run['exit'])->toBe(0, $run['stderr'])
            ->and($steps['a-after-the-change']['rows'] ?? null)->toBe([$tenantA], json_encode($steps['a-after-the-change']))
            ->and($steps['a-after-the-change']['session'])->toBe($tenantA)
            ->and($steps['a-after-the-change']['bind'])->toBe('done')
            ->and($steps['a-back']['rows'])->toBe([$tenantA])
            ->and($steps['b']['rows'])->toBe([$tenantB])
            ->and($steps['nobody']['error'] ?? null)->toBe(Illuminate\Database\QueryException::class);
    } finally {
        $relay->stop(0);
        cleanupTenants([$tenantA, $tenantB]);
    }
});

it('a queue worker whose job loses the database ends in the normal way: the job fails with the real error, logged with company and trace (C-14)', function (): void {
    [$tenantA, $tenantB] = twoCommittedCompanies();
    [$relay, $port] = postgresBehindAForwarder();
    $queue = 'reconnect-guard-'.bin2hex(random_bytes(4));
    $marker = storage_path('framework/testing/'.$queue.'.reached');
    @mkdir(dirname($marker), 0777, true);

    try {
        bindTenant($tenantA);
        Illuminate\Support\Facades\Queue::connection('redis')->pushOn($queue, new Tests\Support\Database\ReadsWhileTheDatabaseGoesAway($marker, $port));

        $worker = new Process([PHP_BINARY, '-d', 'memory_limit='.SCENE_MEMORY_LIMIT_MB.'M', base_path('tests/Support/Database/queue-worker-once.php'), (string) $port, $queue]);
        $worker->setTimeout(120);
        $worker->start();

        // The job has read its own company's rows; now the database goes away under it.
        $deadline = hrtime(true) + 60 * 1_000_000_000;
        while (! is_file($marker) && $worker->isRunning() && hrtime(true) < $deadline) {
            usleep(50_000);
        }
        expect(is_file($marker))->toBeTrue('the job never reached its first read: '.mb_substr($worker->getErrorOutput(), 0, 400))
            ->and(trim((string) file_get_contents($marker)))->toBe($tenantA);
        $relay->stop(0);
        $worker->wait();

        $all = $worker->getOutput().$worker->getErrorOutput();
        expect($all)->not->toContain('Allowed memory size');

        $records = [];
        foreach (explode("\n", $worker->getErrorOutput()) as $line) {
            $record = json_decode($line, true);
            if (is_array($record) && ($record['level_name'] ?? null) === 'ERROR') {
                $records[] = $record;
            }
        }
        $ofTheJob = array_values(array_filter($records, static fn (array $r): bool => ($r['extra']['tenant_id'] ?? null) === $tenantA));

        expect($ofTheJob)->not->toBeEmpty('no error record carries the company of the job: '.mb_substr($all, 0, 600))
            ->and($ofTheJob[0]['extra']['trace_id'] ?? '')->not->toBe('')
            ->and(json_encode($ofTheJob[0]))->toContain('SQLSTATE[08006]')
            ->and(count($records))->toBeLessThanOrEqual(4, 'the failure was written again and again');
    } finally {
        $relay->stop(0);
        @unlink($marker);
        Illuminate\Support\Facades\Redis::connection('durable')->del('queues:'.$queue, 'queues:'.$queue.':reserved', 'queues:'.$queue.':delayed', 'queues:'.$queue.':notify');
        cleanupTenants([$tenantA, $tenantB]);
    }
});

it('a write of the tenant that fails INSIDE a transaction leaves the connection to the transaction', function (): void {
    $tenantId = createTenant()->identifier();
    $connection = Illuminate\Support\Facades\DB::connection('pgsql');
    $level = $connection->transactionLevel();
    expect($level)->toBeGreaterThan(0);

    // The transaction is broken on purpose: every later statement in it is refused.
    try {
        $connection->statement('SELECT 1 / 0');
    } catch (Illuminate\Database\QueryException) {
    }

    expect(fn () => app(App\Support\Tenancy\RlsSession::class)->set($tenantId))->toThrow(Illuminate\Database\QueryException::class);

    expect($connection->getRawPdo())->toBeInstanceOf(PDO::class, 'the connection was dropped under an open transaction')
        ->and($connection->transactionLevel())->toBe($level);
});
