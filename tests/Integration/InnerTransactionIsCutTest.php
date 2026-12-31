<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| A transaction inside a transaction, and the database session is lost in the inner one (ADR 0052, Doc 01 T-01, C-06)
|--------------------------------------------------------------------------
|
| Some code lets inner work fail and goes on. That is right for an error of the work; when the SESSION is gone, all
| that the outer transaction wrote is gone too, and the outer one has to fail, whatever the code inside it catches.
| The connection here is the application's own one under another name, so that a cut does not touch the test's own one.
*/

beforeEach(function (): void {
    DB::connection('pgsql')->rollBack(0); // the test's own one: work "after the commit" would wait for it
    config(['database.connections.pgsql_cut' => config('database.connections.pgsql')]);
    $owner = DB::connection('pgsql_migrator');
    $owner->statement('CREATE TABLE fixture_inner_cut (word text PRIMARY KEY)');
    $owner->statement('GRANT SELECT, INSERT ON fixture_inner_cut TO app');
});

afterEach(function (): void {
    DB::connection('pgsql_cut')->rollBack(0);
    DB::purge('pgsql_cut');
    DB::connection('pgsql_migrator')->statement('DROP TABLE fixture_inner_cut');
});

function cutWrites(string $word): void
{
    DB::connection('pgsql_cut')->insert('INSERT INTO fixture_inner_cut VALUES (?)', [$word]);
}

/** @return list<string> what is really saved */
function cutSaved(): array
{
    return DB::connection('pgsql_migrator')->table('fixture_inner_cut')->orderBy('word')->pluck('word')->all();
}

/** The server ends the session of the running work. The same login may do that. */
function cutSession(): void
{
    config(['database.connections.pgsql_cuts' => config('database.connections.pgsql')]);
    $pid = DB::connection('pgsql_cut')->scalar('SELECT pg_backend_pid()');
    DB::connection('pgsql_cuts')->scalar('SELECT pg_terminate_backend(?, 5000)', [$pid]);
    DB::purge('pgsql_cuts');
}

it('the outer transaction fails as a whole when the session is lost in the inner one, whatever catches the inner error', function (Closure $inner, Closure $goesOn): void {
    $db = DB::connection('pgsql_cut');
    $runs = $late = 0;

    $outer = static function (Connection $db) use ($inner, $goesOn, &$runs, &$late): string {
        $runs++;
        $db->afterCommit(static function () use (&$late): void {
            $late++;
        });
        cutWrites('first');
        try {
            $inner($db);
        } catch (Throwable) {
        }
        $goesOn($db);

        return 'told as done';
    };

    expect(static fn () => $db->transaction($outer, 3))->toThrow(PDOException::class);
    expect(cutSaved())->toBe([])->and($runs)->toBe(1)->and($db->transactionLevel())->toBe(0);

    // Nothing of it is left behind: what is queued now belongs to no transaction and goes out at once.
    $now = 0;
    $db->afterCommit(static function () use (&$now): void {
        $now++;
    });
    expect($now)->toBe(1, 'it waits for the commit of a transaction that is over');

    // The next work is not touched by it.
    $db->transaction(static fn () => cutWrites('next work'));
    expect(cutSaved())->toBe(['next work'])->and($late)->toBe(0);
})->with([
    'a query meets it' => [static fn (Connection $db) => $db->transaction(static function (): void {
        cutSession();
        cutWrites('inner');
    })],
    'the ROLLBACK meets it' => [static fn (Connection $db) => $db->transaction(static function (): never {
        cutSession();
        throw new DomainException('fixture: the inner work fails');
    })],
    'begun and rolled back by hand' => [static function (Connection $db): void {
        $db->beginTransaction();
        cutSession();
        $db->rollBack();
    }],
    'two levels down' => [static fn (Connection $db) => $db->transaction(static fn () => $db->transaction(static function (): void {
        cutSession();
        cutWrites('inner');
    }))],
    'caught two levels down' => [static fn (Connection $db) => $db->transaction(static function () use ($db): void {
        try {
            $db->transaction(static function (): void {
                cutSession();
                cutWrites('inner');
            });
        } catch (Throwable) {
        }
    })],
])->with([
    'it writes once more' => [static fn () => cutWrites('second')],
    'only the COMMIT is left' => [static fn () => null],
    'it opens another inner one' => [static fn (Connection $db) => $db->transaction(static fn () => cutWrites('second'))],
    'it catches every error' => [static function (Connection $db): void {
        foreach (['second', 'third'] as $word) {
            try {
                $db->transaction(static fn () => cutWrites($word));
            } catch (Throwable) {
            }
            try {
                cutWrites($word);
            } catch (Throwable) {
            }
        }
    }],
]);

it('an error of the inner work, with the session alive, takes back the inner work only', function (Closure $fails): void {
    $db = DB::connection('pgsql_cut');

    $answer = $db->transaction(static function () use ($db, $fails): string {
        cutWrites('first');
        try {
            $db->transaction(static function () use ($fails): void {
                cutWrites('inner');
                $fails();
            });
        } catch (UniqueConstraintViolationException|DomainException) {
        }
        cutWrites('second');

        return 'done';
    });

    expect($answer)->toBe('done')->and(cutSaved())->toBe(['first', 'second'])->and($db->transactionLevel())->toBe(0);
})->with([
    'the database refuses the row' => [static fn () => cutWrites('first')],
    'the work gives up' => [static fn () => throw new DomainException('fixture')],
]);
