<?php

declare(strict_types=1);

use App\Domain\Inbox\ReadModels\ListProjector;
use App\Domain\Inbox\ReadModels\SystemViews;
use App\Domain\Inbox\ReadModels\ViewZsets;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/*
 * Doc 07 T-01/BR-01: the lists are "recomputed from truth". Two workers can read the truth of
 * ONE ticket at two moments; what stays in the lists must be the NEWER of the two answers.
 * The second worker here is a real program with its own database connection.
 */

/** @param callable(string $tenantId, User $me): void $scene */
function twoWorkers(callable $scene): void
{
    [$tenant] = ticketFixture('closed');
    activateTenant($tenant);
    $me = User::factory()->create();
    commitFixtures();
    try {
        $scene($tenant->identifier(), $me);
    } finally {
        asPlatformWorker(static fn () => cleanupTenants([$tenant->identifier()]));
    }
}

/** @param array<string, mixed> $attributes */
function lockTicket(string $tenantId, ?string $customerId = null, array $attributes = []): Ticket
{
    return inboxTicketRow($tenantId, anotherConversation($tenantId, 'lock', $customerId), 'open', $attributes)[0];
}

function otherWorker(string $tenantId, int $times, string ...$ticketIds): Process
{
    $worker = new Process([PHP_BINARY, base_path('tests/Support/list-worker.php'), $tenantId, (string) $times, ...$ticketIds], base_path());
    $worker->start();

    return $worker;
}

/** The lists' locks in THIS database (the server has other ones): held, or waited for. */
function listLocks(bool $held): int
{
    return DB::connection('pgsql_platform')->table('pg_locks')->where('locktype', 'advisory')
        ->whereRaw('database = (SELECT oid FROM pg_database WHERE datname = current_database())')
        ->whereIn('classid', [ListProjector::TICKET_LOCK, ListProjector::CUSTOMER_LOCK])->where('granted', $held)->count();
}

/** The other worker has finished — or stands before a lock and waits for us. */
function finishedOrWaiting(Process $worker): string
{
    $until = hrtime(true) + 20_000_000_000;
    while ($worker->isRunning() && hrtime(true) < $until) {
        if (listLocks(false) > 0) {
            return 'waiting';
        }
        usleep(20_000);
    }

    return $worker->isRunning() ? 'stuck' : 'finished';
}

function endWell(Process $worker): void
{
    $worker->wait();
    expect($worker->getOutput().$worker->getErrorOutput())->toEndWith('done');
}

/** Run $between once, at the moment the list worker HAS its answer to the first query that matches. */
function onceAfter(callable $matches, callable $between): void
{
    $armed = true;
    DB::listen(static function (QueryExecuted $query) use (&$armed, $matches, $between): void {
        if ($armed && $matches($query)) {
            $armed = false;
            $between();
        }
    });
}

/** @return array{status: string, my_open: bool} */
function whatTheListsSay(string $ticketId, User $me): array
{
    return [
        'status' => (string) DB::table('ticket_list_items')->where('ticket_id', $ticketId)->value('status'),
        'my_open' => in_array($ticketId, app(ViewZsets::class)->allIds(SystemViews::userView('my_open', $me->identifier())), true),
    ];
}

it('T-01: a worker that read a ticket EARLIER does not write over a worker that read it later — row and list keep the newer answer', function (): void {
    twoWorkers(function (string $tenantId, User $me): void {
        $id = lockTicket($tenantId, null, ['assignee_id' => $me->identifier()])->identifier();
        app(ListProjector::class)->recomputeTicket($id);
        DB::table('tickets')->where('id', $id)->update(['status' => 'resolved']);

        $other = null;
        $was = '';
        onceAfter(
            static fn (QueryExecuted $q): bool => str_starts_with($q->sql, 'select') && str_contains($q->sql, 'from "tickets"') && in_array($id, $q->bindings, true),
            function () use (&$other, &$was, $tenantId, $id): void {
                // This worker holds "resolved" in its hand. The customer writes: open again, and the other worker reads THAT.
                DB::table('tickets')->where('id', $id)->update(['status' => 'open']);
                $other = otherWorker($tenantId, 1, $id);
                $was = finishedOrWaiting($other);
            },
        );
        app(ListProjector::class)->recomputeTicket($id);
        endWell($other);

        expect(whatTheListsSay($id, $me))->toBe(['status' => 'open', 'my_open' => true])
            ->and($was)->toBe('waiting', 'the other worker did not wait for its turn');
    });
});

it('Doc 05 EC-04: the marks of a customer\'s GROUP keep the newer answer too, when each worker has ANOTHER ticket of the customer', function (): void {
    twoWorkers(function (string $tenantId): void {
        $first = lockTicket($tenantId);
        $second = lockTicket($tenantId, (string) $first->customer_id);
        [$a, $b] = [$first->identifier(), $second->identifier()];
        DB::table('tickets')->where('id', $a)->update(['status' => 'resolved']);
        app(ListProjector::class)->recomputeTicket($a);
        app(ListProjector::class)->recomputeTicket($b); // one open chat: no marks
        DB::table('tickets')->where('id', $a)->update(['status' => 'open']);

        $other = null;
        $was = '';
        onceAfter(
            static fn (QueryExecuted $q): bool => str_contains($q->sql, '"older_channel_activity" from "ticket_list_items"'),
            function () use (&$other, &$was, $tenantId, $b): void {
                // This worker saw two open chats. The other chat ends now, and the other worker reads THAT.
                DB::table('tickets')->where('id', $b)->update(['status' => 'resolved']);
                $other = otherWorker($tenantId, 1, $b);
                $was = finishedOrWaiting($other);
            },
        );
        app(ListProjector::class)->recomputeTicket($a);
        endWell($other);

        expect(DB::table('ticket_list_items')->whereIn('ticket_id', [$a, $b])->where('dual_channel', true)->count())->toBe(0, 'a row still says "two chats", but one of them has ended')
            ->and($was)->toBe('waiting');
    });
});

it('a worker never holds TWO ticket locks, also when the customer\'s other tickets change with this one — so no order can block two workers', function (): void {
    [$tenant] = ticketFixture('closed');
    activateTenant($tenant);
    $tenantId = $tenant->identifier();
    $first = lockTicket($tenantId);
    $second = lockTicket($tenantId, (string) $first->customer_id);
    app(ListProjector::class)->recomputeTicket($first->identifier());

    $most = 0;
    $asking = false;
    DB::listen(static function () use (&$most, &$asking): void {
        if (! $asking) {
            $asking = true;
            $most = max($most, DB::table('pg_locks')->where('locktype', 'advisory')->where('classid', ListProjector::TICKET_LOCK)->whereRaw('pid = pg_backend_pid()')->count());
            $asking = false;
        }
    });
    app(ListProjector::class)->recomputeTicket($second->identifier());

    expect(DB::table('ticket_list_items')->where('customer_id', $first->customer_id)->where('dual_channel', true)->count())->toBe(2, 'the other ticket did not change with this one')
        ->and($most)->toBe(1);
});

it('two workers that take the tickets of one customer in OPPOSITE order never block each other', function (): void {
    twoWorkers(function (string $tenantId): void {
        $first = lockTicket($tenantId);
        $second = lockTicket($tenantId, (string) $first->customer_id);
        [$a, $b] = [$first->identifier(), $second->identifier()];
        $deadlocks = static fn (): int => (int) DB::connection('pgsql_platform')->table('pg_stat_database')->whereRaw('datname = current_database()')->value('deadlocks');
        $before = $deadlocks();

        $one = otherWorker($tenantId, 60, $a, $b);
        $two = otherWorker($tenantId, 60, $b, $a);
        for ($i = 0; $one->isRunning() || $two->isRunning(); $i++) { // the group's marks change all the time, so both write both rows
            DB::table('tickets')->where('id', $a)->update(['status' => $i % 2 === 0 ? 'resolved' : 'open']);
            usleep(10_000);
        }
        endWell($one);
        endWell($two);

        expect($deadlocks())->toBe($before)
            ->and(listLocks(true))->toBe(0, 'a lock was left behind');
    });
});

it('a worker that FAILS half way gives its lock back, and the next one repairs row and list', function (): void {
    twoWorkers(function (string $tenantId, User $me): void {
        $id = lockTicket($tenantId, null, ['assignee_id' => $me->identifier()])->identifier();
        $fail = true;
        DB::listen(static function (QueryExecuted $query) use (&$fail): void {
            if ($fail && str_starts_with($query->sql, 'insert into "ticket_list_items"')) {
                $fail = false; // the row is written, the lists are not
                throw new RuntimeException('fixture: the fast cache is away');
            }
        });
        expect(static fn () => app(ListProjector::class)->recomputeTicket($id))->toThrow(RuntimeException::class, 'the fast cache is away')
            ->and(whatTheListsSay($id, $me))->toBe(['status' => 'open', 'my_open' => false]);

        $next = otherWorker($tenantId, 1, $id);
        expect(finishedOrWaiting($next))->toBe('finished', 'the failed worker kept its lock');
        endWell($next);

        expect(whatTheListsSay($id, $me))->toBe(['status' => 'open', 'my_open' => true]);
    });
});

it('a worker that fails at its OWN lists has told the customer\'s other ticket all the same', function (): void {
    [$tenant] = ticketFixture('closed');
    activateTenant($tenant);
    $me = User::factory()->create();
    $first = lockTicket($tenant->identifier(), null, ['assignee_id' => $me->identifier()]);
    $second = lockTicket($tenant->identifier(), (string) $first->customer_id);
    app(ListProjector::class)->recomputeTicket($first->identifier());
    app(ViewZsets::class)->remove(SystemViews::userView('my_open', $me->identifier()), $first->identifier()); // back only when it is told

    $marked = false;
    DB::listen(static function (QueryExecuted $query) use (&$marked): void {
        if (str_starts_with($query->sql, 'update "ticket_list_items" set "dual_channel"')) {
            $marked = true;
        } elseif ($marked && str_starts_with($query->sql, 'select * from "ticket_list_items"')) {
            $marked = false; // the marks of both rows are written, the lists are not
            throw new RuntimeException('fixture: the fast cache is away');
        }
    });
    expect(static fn () => app(ListProjector::class)->recomputeTicket($second->identifier()))->toThrow(RuntimeException::class, 'the fast cache is away')
        ->and(whatTheListsSay($first->identifier(), $me))->toBe(['status' => 'open', 'my_open' => true]);
});

it('Doc 06 FR-18: somebody who stopped following does not come back into the list through a worker that read the followers earlier', function (): void {
    twoWorkers(function (string $tenantId, User $me): void {
        $id = lockTicket($tenantId)->identifier();
        DB::table('ticket_followers')->insert(['id' => (string) Str::uuid7(), 'ticket_id' => $id, 'user_id' => $me->identifier(), 'tenant_id' => $tenantId]);
        app(ListProjector::class)->recomputeTicket($id);

        $other = null;
        onceAfter(
            static fn (QueryExecuted $q): bool => str_starts_with($q->sql, 'select "user_id" from "ticket_followers"'),
            function () use (&$other, $tenantId, $id, $me): void {
                DB::table('ticket_followers')->where('ticket_id', $id)->delete();
                $other = otherWorker($tenantId, 0, $id, $me->identifier()); // 0 times: the event "no longer follows"
                finishedOrWaiting($other);
            },
        );
        app(ListProjector::class)->recomputeTicket($id);
        endWell($other);

        expect(app(ViewZsets::class)->allIds(SystemViews::userView('following', $me->identifier())))->toBe([]);
    });
});

it('an id in capital letters is the same ticket, so it is the same lock', function (): void {
    [$tenant] = ticketFixture('closed');
    activateTenant($tenant);
    $id = lockTicket($tenant->identifier())->identifier();
    $keys = [];
    DB::listen(static function (QueryExecuted $query) use (&$keys): void {
        if (str_contains($query->sql, 'pg_advisory_lock(')) {
            $keys[] = $query->bindings[2];
        }
    });
    app(ListProjector::class)->recomputeTicket(strtoupper($id));

    expect($keys)->toBe([$id]);
});

it('a lock that is not given back does not stop the lists: after two seconds the work is done without it, and the log says so', function (): void {
    twoWorkers(function (string $tenantId, User $me): void {
        $id = lockTicket($tenantId, null, ['assignee_id' => $me->identifier()])->identifier();
        $holder = DB::connection('pgsql_platform');
        $holder->select('SELECT pg_advisory_lock(?, hashtext(?))', [ListProjector::TICKET_LOCK, $id]);
        Log::spy();
        try {
            app(ListProjector::class)->recomputeTicket($id);
        } finally {
            $holder->select('SELECT pg_advisory_unlock(?, hashtext(?))', [ListProjector::TICKET_LOCK, $id]);
        }

        expect(whatTheListsSay($id, $me))->toBe(['status' => 'open', 'my_open' => true])
            ->and(DB::selectOne("SELECT current_setting('lock_timeout') AS t")->t)->toBe('5s', 'the time limit of the connection was not put back');
        Log::shouldHaveReceived('warning')->once();
    });
});
