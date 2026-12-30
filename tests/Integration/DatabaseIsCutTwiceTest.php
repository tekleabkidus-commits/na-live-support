<?php

declare(strict_types=1);

use App\Support\Database\DatabaseAway;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

/*
|--------------------------------------------------------------------------
| The two programs that run on and on wait for the database, however it goes away (ADR 0024, Doc 01 T-03)
|--------------------------------------------------------------------------
|
| The framework makes a new connection once by itself. When that one is cut as well, the program
| gets the error; PDO gives it no code of its own then (HY000), only the sentence of the server.
| Here the database really cuts: the program waits for a table that the test holds, and its
| session is ended, again and again.
|
*/

it('goes on when the database cuts it off several times in a row', function (string $command, string $table): void {
    $program = new Process([PHP_BINARY, 'artisan', ...explode(' ', $command)], base_path(), ['APP_ENV' => 'local', 'DB_DATABASE' => (string) config('database.connections.pgsql.database')], timeout: 90);
    $owner = DB::connection('pgsql_migrator');
    $waiting = static fn (int $after): ?object => DB::connection('pgsql_platform')->selectOne( // not in the owner's transaction: its view of the sessions stands still

        'SELECT a.pid, a.usename FROM pg_locks l JOIN pg_stat_activity a ON a.pid = l.pid
         WHERE NOT l.granted AND l.relation = to_regclass(?) AND a.pid <> ? AND a.datname = current_database()', [$table, $after]);

    try {
        $owner->beginTransaction();
        $owner->statement("LOCK TABLE {$table} IN ACCESS EXCLUSIVE MODE");
        $program->start();

        $cut = 0;
        $until = hrtime(true) + 40e9;
        for ($last = 0; $cut < 4 && $program->isRunning() && hrtime(true) < $until; usleep(20_000)) {
            $session = $waiting($last);
            if ($session !== null) {
                $as = $session->usename === config('database.connections.pgsql.username') ? 'pgsql' : 'pgsql_platform';
                DB::connection($as)->select('SELECT pg_terminate_backend(?, 5000)', [$session->pid]);
                $last = (int) $session->pid;
                $cut++;
            }
        }
        $owner->rollBack();
        sleep(2);

        expect($program->isRunning())->toBeTrue('it ended after '.$cut.' cuts: '.$program->getOutput().$program->getErrorOutput())
            ->and($cut)->toBe(4)
            ->and($program->getOutput())->toMatch('/not re.* yet/');
    } finally {
        $owner->rollBack(0);
        $program->stop(5);
    }
})->with([
    'the lanes' => ['lanes:supervise --interval=1', 'tenants'],
    'the relay' => ['outbox:relay', 'outbox'],
]);

it('waits for a database that is away; every other error still ends the program', function (string $code, string $says, bool $away): void {
    $error = new PDOException("SQLSTATE[{$code}]: {$says}");
    $error->errorInfo = [$code, 7, $says];

    expect(DatabaseAway::isCauseOf(new QueryException('pgsql', 'select 1', [], $error)))->toBe($away);
})->with([
    'no table yet' => ['42P01', 'Undefined table: 7 ERROR: relation "tenants" does not exist', true],
    'no connection' => ['08006', '[7] connection to server failed', true],
    'cut while it is used' => ['HY000', 'General error: 7 FATAL: terminating connection due to administrator command', true],
    'the framework\'s own sentence' => ['HY000', 'General error: 7 server closed the connection unexpectedly', true],
    'a general error of another kind' => ['HY000', 'General error: 7 ERROR: something else', false],
    'no right to read' => ['42501', 'Insufficient privilege: 7 ERROR: permission denied for table tenants', false],
    'a wrong column' => ['42703', 'Undefined column: 7 ERROR: column "x" does not exist', false],
]);

it('asks only the database\'s own sentence, never our query or its values', function (string $code, string $says): void {
    $error = new PDOException("SQLSTATE[{$code}]: {$says}");
    $error->errorInfo = [$code, 7, $says];
    $query = new QueryException('pgsql', 'update "outbox" set "last_error" = ?', ['server closed the connection unexpectedly; terminating connection'], $error);

    expect($query->getMessage())->toContain('terminating connection')
        ->and(DatabaseAway::isCauseOf($query))->toBeFalse();
})->with([
    'no right to write' => ['42501', 'Insufficient privilege: 7 ERROR: permission denied for table outbox'],
    'a general error of another kind' => ['HY000', 'General error: 7 ERROR: something else'],
    'a sentence that only sounds like it, with a code of its own' => ['P0001', 'Raise exception: 7 ERROR: server closed the connection unexpectedly'],
]);
