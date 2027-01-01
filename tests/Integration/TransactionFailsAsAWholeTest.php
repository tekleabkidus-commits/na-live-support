<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| All that a transaction wrote is saved, or its caller hears that it was not (ADR 0052, Doc 01 T-01, C-06)
|--------------------------------------------------------------------------
|
| Some code lets a part of its work fail and goes on. When the SESSION is gone, or the server has refused a question and
| nobody went back to a savepoint, all that the transaction wrote is gone too: then it has to fail, whatever the code
| inside it catches. Without that the caller is told "done", and the work that waits for the commit runs.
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

it('a transaction in which the server refused a question fails at its COMMIT, also when the error was caught and nothing is asked after it', function (Closure $work, bool $byHand): void {
    $db = DB::connection('pgsql_cut');
    $late = 0;
    $whole = static function () use ($db, $work, &$late): void {
        $db->afterCommit(static function () use (&$late): void {
            $late++;
        });
        cutWrites('first');
        $work($db);
    };

    expect(static function () use ($db, $whole, $byHand): void {
        if (! $byHand) {
            $db->transaction($whole);

            return;
        }
        $db->beginTransaction();
        try {
            $whole();
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    })->toThrow(PDOException::class, 'current transaction is aborted');
    expect(cutSaved())->toBe([])->and($late)->toBe(0)->and($db->transactionLevel())->toBe(0);

    $db->transaction(static fn () => cutWrites('next work'));
    expect(cutSaved())->toBe(['next work'])->and($late)->toBe(0);
})->with([
    'a row that is there already' => [static function (): void {
        try {
            cutWrites('first');
        } catch (UniqueConstraintViolationException) {
        }
    }],
    'a deadlock in the inner transaction' => [static function (Connection $db): void {
        try {
            $db->transaction(static fn () => $db->statement("DO $$ BEGIN RAISE EXCEPTION 'deadlock detected' USING ERRCODE = '40P01'; END $$"));
        } catch (DeadlockException) {
        }
    }],
    'caught inside the inner transaction' => [static fn (Connection $db) => $db->transaction(static function (): void {
        try {
            cutWrites('first');
        } catch (UniqueConstraintViolationException) {
        }
    })],
])->with(['a closure' => false, 'by hand' => true]);

it('a commit() by hand that fails leaves its level to the caller, like the framework', function (): void {
    $db = DB::connection('pgsql_cut');
    $broken = static function (bool $rollsBack) use ($db): void {
        $db->beginTransaction();
        try {
            try {
                $db->statement('SELECT 1/0');
            } catch (QueryException) {
            }
            $db->commit();
        } catch (PDOException $e) {
            if ($rollsBack) {
                $db->rollBack();
            }
            throw $e;
        }
    };
    $refused = 'current transaction is aborted';

    // The usual catch { rollBack(); throw; }: an outer transaction lives on, and is saved as a whole.
    $db->transaction(static function () use ($db, $broken, $refused): void {
        cutWrites('outer, before');
        expect(static fn () => $broken(true))->toThrow(PDOException::class, $refused);
        expect($db->transactionLevel())->toBe(1);
        cutWrites('outer, after');
    });
    expect(cutSaved())->toBe(['outer, after', 'outer, before'])->and($db->transactionLevel())->toBe(0);

    // A caller who does nothing more: the level stays open, and all that follows says so. Nothing is saved alone.
    expect(static fn () => $broken(false))->toThrow(PDOException::class, $refused);
    expect($db->transactionLevel())->toBe(1)
        ->and(static fn () => cutWrites('alone'))->toThrow(PDOException::class, $refused);
    $db->rollBack();
    cutWrites('next work');
    expect(cutSaved())->toBe(['next work', 'outer, after', 'outer, before']);
});

it('an error that never reached the server does not end the transaction', function (): void {
    $db = DB::connection('pgsql_cut');

    $db->transaction(static function () use ($db): void {
        cutWrites('first');
        try {
            $db->select('SELECT :name, ?', ['PHP refuses the mixture']);
        } catch (QueryException) {
        }
    });

    expect(cutSaved())->toBe(['first']);
});

it('the server is asked only after a failed question: a healthy transaction costs nothing more, also right after a broken one', function (): void {
    $db = DB::connection('pgsql_cut');
    /** @var array{host: string, port: int|string, database: string, username: string, password: string} $c */
    $c = config('database.connections.pgsql_cut');
    $db->setPdo($session = new class("pgsql:host={$c['host']};port={$c['port']};dbname={$c['database']}", $c['username'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]) extends PDO
    {
        public int $asked = 0;

        public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
        {
            $this->asked++;

            return parent::query($query);
        }
    });

    $healthy = static fn () => $db->transaction(static fn () => $db->transaction(static fn () => $db->select('SELECT 1')));
    $healthy();
    expect($session->asked)->toBe(0);

    try {
        $db->transaction(static fn () => $db->statement('SELECT 1/0'));
    } catch (QueryException) {
    }
    $healthy();
    expect($session->asked)->toBe(0);

    $db->transaction(static function () use ($db): void {
        try {
            $db->transaction(static fn () => $db->statement('SELECT 1/0'));
        } catch (QueryException) {
        }
    });
    expect($session->asked)->toBe(1);
});
