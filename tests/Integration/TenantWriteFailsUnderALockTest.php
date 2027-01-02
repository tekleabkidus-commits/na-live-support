<?php

declare(strict_types=1);

use App\Domain\Customers\Merge\CustomerMerge;
use App\Domain\Sms\Gateways\FixtureGatewaySeeder;
use App\Models\User;
use App\Support\Tenancy\RlsSession;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Symfony\Component\Process\Process;

require_once __DIR__.'/../Feature/Sms/PipelineSupport.php';

/*
|--------------------------------------------------------------------------
| A write of the tenant that fails on a connection that lives (N-01, Doc 01 T-05)
|--------------------------------------------------------------------------
|
| The session keeps no old company, and it keeps its locks. The write is slow for the values the test
| names (a function of the same name in a schema of the test, seen by this session only), and PostgreSQL
| ends it by its own statement time limit: SQLSTATE 57014. Some helpers live in ScheduledRunsAloneTest
| and in the customer tests, so this file runs together with them.
*/

const SLOW_SCHEMA = 'zz_slow_tenant_write';

/** @param list<string> $alsoSlow */
function slowTenantWriteFor(string $tenantId, array $alsoSlow = [], bool $onlyOnce = false): void
{
    $slow = implode(', ', array_map(static fn (string $value): string => "'{$value}'", [$tenantId, ...$alsoSlow]));
    $owner = DB::connection('pgsql_migrator');
    $owner->statement('DROP SCHEMA IF EXISTS '.SLOW_SCHEMA.' CASCADE');
    $owner->statement('CREATE SCHEMA '.SLOW_SCHEMA);
    // A sequence counts also when the statement is ended: with $onlyOnce the second try is quick.
    $owner->statement('CREATE SEQUENCE '.SLOW_SCHEMA.'.tries');
    $owner->statement('GRANT USAGE ON SEQUENCE '.SLOW_SCHEMA.'.tries TO app');
    $when = $onlyOnce ? "AND nextval('".SLOW_SCHEMA.".tries') = 1" : '';
    $owner->statement('CREATE FUNCTION '.SLOW_SCHEMA.".set_config(n text, v text, l boolean) RETURNS text LANGUAGE plpgsql AS \$\$ BEGIN IF v IN ({$slow}) {$when} THEN PERFORM pg_sleep(20); END IF; RETURN pg_catalog.set_config(n, v, l); END \$\$");
    $owner->statement('GRANT USAGE ON SCHEMA '.SLOW_SCHEMA.' TO app');

    $state = 'waiting';
    DB::connection('pgsql')->beforeExecuting(static function (string $query, array $bindings, $connection) use ($tenantId, &$state): void {
        $isWrite = str_contains($query, "set_config('app.tenant_id'");
        if ($state === 'waiting' && $isWrite && ($bindings[0] ?? null) === $tenantId) {
            $state = 'slow';
            $connection->getPdo()->exec('SET search_path = '.SLOW_SCHEMA.", pg_catalog, public; SET statement_timeout = '200ms'");
        } elseif ($state === 'slow') {
            $state = 'done';
            // Only where the same session is still there; a new one never had these settings.
            if ($connection->getRawPdo() instanceof PDO) {
                $connection->getRawPdo()->exec('RESET search_path; RESET statement_timeout');
            }
        }
    });
}

function dropSlowTenantWrite(): void
{
    DB::connection('pgsql_migrator')->statement('DROP SCHEMA IF EXISTS '.SLOW_SCHEMA.' CASCADE');
}

/** @return array{exit: ?int, output: string, second: ?string, logs: list<string>, error: ?Throwable} */
function sweepWithSecondRun(string $command, ?string $query, ?Closure $before = null): array
{
    commitFixtures();
    $second = null;
    $logs = [];
    Log::listen(static function ($line) use (&$logs): void {
        $logs[] = $line->message.' '.json_encode(array_intersect_key($line->context, ['error' => 1, 'tenant_id' => 1]));
    });
    DB::listen(static function ($event) use ($command, $query, $before, &$second): void {
        if ($query !== null && $second === null && preg_match($query, $event->sql) === 1) {
            $second = '';
            $before?->__invoke();
            $run = new Process([PHP_BINARY, 'artisan', ...explode(' ', $command)], base_path(), [
                'APP_ENV' => 'local', 'QUEUE_CONNECTION' => 'sync', 'TELEGRAM_API_BASE' => 'http://mock-telegram:8081', 'LOG_CHANNEL' => 'stderr',
            ], timeout: 60);
            $run->run();
            $second = $run->getOutput().$run->getErrorOutput();
        }
    });
    $exit = $error = null;
    try {
        $exit = asPlatformWorker(static fn (): int => Artisan::call($command));
    } catch (Throwable $e) {
        $error = $e;
    }

    return ['exit' => $exit, 'output' => Artisan::output(), 'second' => $second, 'logs' => $logs, 'error' => $error];
}

function lostLockWarnings(array $logs): int
{
    return count(array_filter($logs, static fn (string $l): bool => str_contains($l, 'the lock was not held any more')));
}

it('telegram:window-sweep: the first company fails, the next one is worked on, and a second run beside it changes nothing twice', function (): void {
    $failing = windowEndingIn('1 day');
    $scene = windowEndingIn('3 seconds');
    slowTenantWriteFor($failing['tenant']);
    try {
        $r = sweepWithSecondRun('telegram:window-sweep', '/^select "channel", "channel_ref_id", "reply_window_expires_at"/', static fn () => DB::select('SELECT pg_sleep(3)'));
        anotherRun('telegram:window-sweep');
        expect($r['exit'])->toBe(1)
            ->and(implode("\n", $r['logs']))->toContain('57014')
            ->and($r['second'])->toContain('is already running')
            ->and(lostLockWarnings($r['logs']))->toBe(0)
            ->and(outboxCount($scene['tenant'], 'telegram.window.expired'))->toBe(1)
            ->and(DB::connection('pgsql_platform')->table('conversations')->where('id', $scene['conversation'])->value('reply_window_state'))->toBe('expired');
    } finally {
        dropSlowTenantWrite();
        cleanupTenants([$failing['tenant'], $scene['tenant']]);
    }
});

it('telegram:health-poll: the same', function (): void {
    $failing = windowEndingIn('1 day');
    $scene = windowEndingIn('1 day');
    DB::connection('pgsql')->table('telegram_bots')->where('id', $scene['bot'])->update(['health_status' => 'down']);
    config(['telegram.api_base' => 'http://mock-telegram:8081']);
    app()->forgetInstance(App\Domain\Telegram\Api\TelegramBotApi::class);
    app()->forgetInstance(App\Domain\Telegram\Api\TelegramApi::class);
    slowTenantWriteFor($failing['tenant']);
    try {
        $r = sweepWithSecondRun('telegram:health-poll', '/^select "health_status" from "telegram_bots"/');
        expect($r['exit'])->toBe(1)
            ->and(implode("\n", $r['logs']))->toContain('57014')
            ->and($r['second'])->toContain('is already running')
            ->and(lostLockWarnings($r['logs']))->toBe(0)
            ->and(outboxCount($scene['tenant'], 'channel.health.changed'))->toBe(1);
    } finally {
        dropSlowTenantWrite();
        cleanupTenants([$failing['tenant'], $scene['tenant']]);
    }
});

it('sms:circuit-probe: the same', function (): void {
    $make = static function (): string {
        $tenant = activateTenant(createTenant());
        bindTenant($tenant);
        $gateway = app(FixtureGatewaySeeder::class)->seed('00000000-0000-7000-8000-0000000000aa')['geezsms'];
        commitFixtures();
        $platform = DB::connection('pgsql_platform');
        $platform->table('sms_gateways')->insert([
            'id' => (string) Illuminate\Support\Str::uuid7(), 'name' => 'Fixture Alone Gateway', 'circuit_state' => 'open', 'health' => 'down',
            'circuit_opened_at' => DB::raw("clock_timestamp() - interval '5 minutes'"),
        ] + (array) $platform->table('sms_gateways')->where('id', $gateway->identifier())->first());

        return $tenant->identifier();
    };
    [$failing, $tenant] = [$make(), $make()];
    slowTenantWriteFor($failing);
    try {
        $r = sweepWithSecondRun('sms:circuit-probe', '/^select \* from "sms_gateways" where "circuit_state"/');
        $changed = DB::connection('pgsql_platform')->table('audit_log')->where('tenant_id', $tenant)->where('action_key', 'sms.gateway.circuit_changed')->count();
        expect($r['exit'])->toBe(1)
            ->and(implode("\n", $r['logs']))->toContain('57014')
            ->and($r['second'])->toContain('is already running')
            ->and(lostLockWarnings($r['logs']))->toBe(0)
            ->and($changed)->toBe(1);
    } finally {
        dropSlowTenantWrite();
        cleanupTenants([$failing, $tenant]);
    }
});

it('sms:release-held: a sweep that does not go on ends with the error; nothing is half done and the next run does it once', function (): void {
    $a = smsDueFor('sms_hold_release', 'held');
    $b = smsDueFor('sms_hold_release', 'held');
    slowTenantWriteFor($a);
    try {
        $r = sweepWithSecondRun('sms:release-held', null);
        $first = [outboxCount($a, 'sms.queued'), outboxCount($b, 'sms.queued')];
        $next = anotherRun('sms:release-held');
        expect($r['error']?->getMessage())->toContain('57014')
            ->and($first)->toBe([0, 0])
            ->and([outboxCount($a, 'sms.queued'), outboxCount($b, 'sms.queued')])->toBe([1, 1]);
    } finally {
        dropSlowTenantWrite();
        cleanupTenants([$a, $b]);
    }
});

it('a merge whose tenant write fails between two steps leaves nothing, a second merge beside it is told the truth, and the next one works', function (): void {
    legacyIdentityShapeEnforce();
    $tenantId = createTenant()->identifier();
    [$survivor, $merged] = [enforcedCustomer($tenantId, '2026-05-01 10:00:00+00'), enforcedCustomer($tenantId, '2026-06-01 10:00:00+00')];
    $actor = User::factory()->create()->identifier();
    $conversation = anchoredConversation($tenantId, $merged, 'chat-slow');
    $ticket = rollupTicket($tenantId, $conversation, $merged, 'open');
    commitFixtures();
    $db = DB::connection('pgsql');
    $look = DB::connection('pgsql_platform');
    $another = static function () use ($tenantId, $survivor, $merged, $actor): string {
        $run = new Process([PHP_BINARY, 'tests/Support/merge-now.php', $tenantId, $survivor, $merged, $actor], base_path(), timeout: 60);
        $run->run();

        return $run->getOutput().$run->getErrorOutput();
    };
    // What everybody else sees: whose the chat and its ticket are, whether the profile is merged, and the records of a merge.
    $seen = static fn (): array => [
        $look->table('conversations')->where('id', $conversation)->value('customer_id'),
        $look->table('tickets')->where('id', $ticket)->value('customer_id'),
        $look->table('customers')->where('id', $merged)->value('merged_into_id'),
        $look->table('customer_merge_snapshots')->where('merged_id', $merged)->whereNull('undone_at')->count(),
    ];
    $nothing = [$merged, $merged, null, 0];
    /** @var array<string, array{told: string, open: int, seen: array<mixed>}> $second what the merges beside it were told, and what was true then */
    $second = [];
    $beside = static function (string $when) use (&$second, $another, $db, $seen): void {
        $second[$when] = ['told' => $another(), 'open' => $db->transactionLevel(), 'seen' => $seen()];
    };
    // The first merge has given everything back, and still holds the two profiles.
    Event::listen(static function (Illuminate\Database\Events\TransactionRolledBack $event) use (&$second, $beside): void {
        if ($event->connectionName === 'pgsql' && isset($second['inside']) && ! isset($second['given back'])) {
            $beside('given back');
        }
    });
    try {
        $error = null;
        try {
            app(CustomerMerge::class)->execute($survivor, $merged, [], 'fixture: same player', $actor, static function (string $chunk) use ($tenantId, $beside): void {
                if ($chunk === 'conversations') {
                    $beside('inside'); // the chat is moved, the ticket is not
                    slowTenantWriteFor($tenantId);
                    app(RlsSession::class)->set($tenantId);
                }
            });
        } catch (Throwable $e) {
            $error = $e;
        }
        dropSlowTenantWrite();

        // The write failed in the middle, and nothing of the merge is there.
        expect($error)->toBeInstanceOf(App\Domain\Customers\Merge\MergeNotDone::class)
            ->and($error?->getPrevious()?->getMessage())->toContain('57014')->toContain('set_config')
            ->and($seen())->toBe($nothing, 'the two profiles are half merged');

        // Both others really ran at their moment, beside a merge that was not over. "Merged" would have been a lie.
        expect(array_keys($second))->toBe(['inside', 'given back']);
        foreach ($second as $when => $one) {
            expect($one['told'])->toContain('MergeRunning')->not->toStartWith('merged')
                ->and($one['seen'])->toBe($nothing, $when);
        }
        expect($second['inside']['open'])->toBe(1, 'the first merge was not inside its transaction')
            ->and($second['given back']['open'])->toBe(0);

        // Nothing is left that stops the next one: it says "merged", and it is.
        expect($another())->toBe('merged')
            ->and($seen())->toBe([$survivor, $survivor, $survivor, 1]);
    } finally {
        dropSlowTenantWrite();
        cleanupTenants([$tenantId]);
    }
});

/** The session of the tenant connection, asked without the application: its number, and whether it holds this lock. */
function sessionHolds(int $session, int $key): bool
{
    return DB::connection('pgsql_platform')->table('pg_locks')->where('locktype', 'advisory')->where('pid', $session)->where('objid', $key)->exists();
}

/** @return array{rows: list<string>, error: ?string} what a read of the tenants table sees now */
function tenantsSeenNow(): array
{
    try {
        return ['rows' => DB::connection('pgsql')->table('tenants')->pluck('id')->all(), 'error' => null];
    } catch (Illuminate\Database\QueryException $e) {
        return ['rows' => [], 'error' => (string) $e->getCode()];
    }
}

it('N-01: after a failed write the session keeps no old company, and it keeps its lock; the next good write works', function (): void {
    [$old, $next] = [createTenant()->identifier(), createTenant()->identifier()];
    commitFixtures();
    $db = DB::connection('pgsql');
    try {
        bindTenant($old);
        expect(tenantsSeenNow()['rows'])->toBe([$old]);
        $session = (int) $db->scalar('SELECT pg_backend_pid()');
        $db->select('SELECT pg_advisory_lock(?)', [424242]);

        slowTenantWriteFor($next);
        app(App\Support\Tenancy\TenantContext::class)->clear();
        expect(fn () => app(RlsSession::class)->set($next))->toThrow(Illuminate\Database\QueryException::class, '57014');

        // Nothing of the old company: row level security refuses the read (the session names no company).
        expect(tenantsSeenNow())->toBe(['rows' => [], 'error' => '22P02'])
            ->and((int) $db->scalar('SELECT pg_backend_pid()'))->toBe($session)
            ->and(sessionHolds($session, 424242))->toBeTrue('the lock went with the failed write');

        dropSlowTenantWrite();
        bindTenant($next);
        expect(tenantsSeenNow()['rows'])->toBe([$next]);
    } finally {
        dropSlowTenantWrite();
        $db->disconnect(); // the lock goes with the session
        cleanupTenants([$old, $next]);
    }
});

it('N-01: when the session cannot be emptied either, it is given up: the lock goes, and nothing of the old company is readable', function (): void {
    [$old, $next] = [createTenant()->identifier(), createTenant()->identifier()];
    commitFixtures();
    $db = DB::connection('pgsql');
    try {
        bindTenant($old);
        $session = (int) $db->scalar('SELECT pg_backend_pid()');
        $db->select('SELECT pg_advisory_lock(?)', [424243]);

        slowTenantWriteFor($next, alsoSlow: ['']);
        app(App\Support\Tenancy\TenantContext::class)->clear();
        expect(fn () => app(RlsSession::class)->set($next))->toThrow(Illuminate\Database\QueryException::class, '57014');

        expect(tenantsSeenNow()['rows'])->toBe([])
            ->and(tenantsSeenNow()['error'])->not->toBeNull()
            ->and((int) $db->scalar('SELECT pg_backend_pid()'))->not->toBe($session)
            ->and(sessionHolds($session, 424243))->toBeFalse();
    } finally {
        dropSlowTenantWrite();
        $db->disconnect();
        cleanupTenants([$old, $next]);
    }
});

it('N-01: a CLEAR that fails on a living connection leaves no company in the session', function (bool $canBeEmptied): void {
    $old = createTenant()->identifier();
    commitFixtures();
    $db = DB::connection('pgsql');
    try {
        bindTenant($old);
        $session = (int) $db->scalar('SELECT pg_backend_pid()');
        slowTenantWriteFor('', onlyOnce: $canBeEmptied);
        app(App\Support\Tenancy\TenantContext::class)->clear();
        expect(fn () => app(RlsSession::class)->clear())->toThrow(Illuminate\Database\QueryException::class, '57014');

        expect(tenantsSeenNow()['rows'])->toBe([])
            ->and((int) $db->scalar('SELECT pg_backend_pid()') === $session)->toBe($canBeEmptied);
    } finally {
        dropSlowTenantWrite();
        $db->disconnect();
        cleanupTenants([$old]);
    }
})->with(['emptied at the second try' => true, 'given up' => false]);

it('N-01: a write that fails because the connection was LOST gives the connection up, also when the framework has a new session already', function (): void {
    $tenant = createTenant()->identifier();
    commitFixtures();
    $db = DB::connection('pgsql');
    try {
        bindTenant($tenant);
        // The framework takes the first failure for a lost connection, makes a new session, and the
        // same write fails there again.
        app()->instance(Illuminate\Contracts\Database\LostConnectionDetector::class, new class implements Illuminate\Contracts\Database\LostConnectionDetector
        {
            public function causedByLostConnection(Throwable $e): bool
            {
                return str_contains($e->getMessage(), '57014');
            }
        });
        slowTenantWriteFor($tenant);
        $again = true;
        Event::listen(static function (Illuminate\Database\Events\ConnectionEstablished $event) use (&$again): void {
            if ($again && $event->connectionName === 'pgsql') {
                $again = false;
                $event->connection->getPdo()->exec('SET search_path = '.SLOW_SCHEMA.", pg_catalog, public; SET statement_timeout = '200ms'");
            }
        });
        expect(fn () => app(RlsSession::class)->set($tenant))->toThrow(Illuminate\Database\QueryException::class, '57014')
            ->and($again)->toBeFalse('the framework made no new session');

        // The company is bound: the next query puts it into the next session.
        expect(tenantsSeenNow())->toBe(['rows' => [$tenant], 'error' => null]);
    } finally {
        dropSlowTenantWrite();
        $db->disconnect();
        cleanupTenants([$tenant]);
    }
});

it('N-01: a transaction that ends does not bring the company from before it back', function (bool $broken, string $end): void {
    [$old, $new] = [createTenant()->identifier(), createTenant()->identifier()];
    commitFixtures();
    $db = DB::connection('pgsql');
    try {
        bindTenant($old);
        $db->beginTransaction();
        if ($end === 'savepoint') {
            $db->beginTransaction();
        }
        if ($broken) {
            try {
                $db->statement('SELECT 1 / 0');
            } catch (Illuminate\Database\QueryException) {
            }
            expect(fn () => bindTenant($new))->toThrow(Illuminate\Database\QueryException::class, '25P02');
        } else {
            bindTenant($new);
        }

        match (true) {
            // The COMMIT of a broken transaction saves nothing and says so (ADR 0055); its level has ended all the same.
            $end === 'commit' && $broken => expect(fn () => $db->commit())->toThrow(PDOException::class, 'current transaction is aborted'),
            $end === 'commit' => $db->commit(),
            default => $db->rollBack(),
        };
        if ($end === 'rollback, then the next transaction') {
            $db->beginTransaction();
        }

        expect(tenantsSeenNow())->toBe(['rows' => [$new], 'error' => null]);

        // And it stays so when the rest ends as well.
        while ($db->transactionLevel() > 0) {
            $db->rollBack();
        }
        expect(tenantsSeenNow())->toBe(['rows' => [$new], 'error' => null]);
    } finally {
        while ($db->transactionLevel() > 0) {
            $db->rollBack();
        }
        cleanupTenants([$old, $new]);
    }
})->with(['a good write' => false, 'a write in a broken transaction' => true])
    ->with(['rollback', 'rollback, then the next transaction', 'savepoint', 'commit']);

it('N-01: a CLEAR inside a transaction stays a clear after its rollback', function (): void {
    $old = createTenant()->identifier();
    commitFixtures();
    $db = DB::connection('pgsql');
    try {
        bindTenant($old);
        $db->beginTransaction();
        app(App\Support\Tenancy\TenantContext::class)->clear();
        app(RlsSession::class)->clear();
        $db->rollBack();

        expect(tenantsSeenNow())->toBe(['rows' => [], 'error' => '22P02'])
            ->and(app(RlsSession::class)->current())->toBe('');
    } finally {
        cleanupTenants([$old]);
    }
});

it('a connection that is lost inside a transaction: the caller sees that error, and the next query reads the bound company', function (): void {
    [$old, $new] = [createTenant()->identifier(), createTenant()->identifier()];
    commitFixtures();
    $db = DB::connection('pgsql');
    config(['database.connections.pgsql_second' => config('database.connections.pgsql')]);
    try {
        bindTenant($old);
        $error = null;
        try {
            $db->transaction(function () use ($db, $new): void {
                bindTenant($new);
                DB::connection('pgsql_second')->scalar('SELECT pg_terminate_backend(?, 5000)', [$db->scalar('SELECT pg_backend_pid()')]);
                $db->table('tenants')->where('name', 'the query of the caller')->count();
            });
        } catch (Throwable $e) {
            $error = $e;
        }

        // The framework's own rollback on the lost connection names the loss; no write of ours is in it.
        expect($error?->getMessage())->toContain('no connection to the server')->not->toContain('set_config')
            ->and($db->transactionLevel())->toBe(0)
            ->and(tenantsSeenNow())->toBe(['rows' => [$new], 'error' => null]);
    } finally {
        DB::purge('pgsql_second');
        cleanupTenants([$old, $new]);
    }
});

it('a broken outer transaction keeps its own error: the write that is made again does not take its place', function (): void {
    [$old, $new] = [createTenant()->identifier(), createTenant()->identifier()];
    commitFixtures();
    $db = DB::connection('pgsql');
    try {
        bindTenant($old);
        $db->beginTransaction();
        try {
            $db->transaction(function () use ($db, $new): void {
                bindTenant($new);
                $db->statement("DO $$ BEGIN RAISE EXCEPTION 'deadlock detected' USING ERRCODE = '40P01'; END $$");
            });
        } catch (Illuminate\Database\DeadlockException) {
        }
        // For a deadlock the framework only counts down, without a way back to the savepoint: the outer one is broken now.
        expect($db->transactionLevel())->toBe(1);

        expect(fn () => $db->table('tenants')->where('name', 'the query of the caller')->count())
            ->toThrow(Illuminate\Database\QueryException::class, 'the query of the caller');

        $db->rollBack();
        expect(tenantsSeenNow())->toBe(['rows' => [$new], 'error' => null]);
    } finally {
        while ($db->transactionLevel() > 0) {
            $db->rollBack();
        }
        cleanupTenants([$old, $new]);
    }
});

it('the write that is made again after a transaction fails: the caller sees that error, and its query is not asked', function (): void {
    [$old, $new] = [createTenant()->identifier(), createTenant()->identifier()];
    commitFixtures();
    $db = DB::connection('pgsql');
    $asked = [];
    try {
        bindTenant($old);
        $db->beginTransaction();
        bindTenant($new);
        $db->rollBack();
        slowTenantWriteFor($new);
        DB::listen(static function ($event) use (&$asked): void {
            $asked[] = $event->sql;
        });

        // A query that row level security has nothing to say about: only the error of the write can stop it.
        expect(fn () => $db->select("SELECT 'the query of the caller'"))->toThrow(Illuminate\Database\QueryException::class, '57014')
            ->and($asked)->not->toContain("SELECT 'the query of the caller'");

        // As after every failed write: nobody's rows, until the next good one.
        dropSlowTenantWrite();
        expect(tenantsSeenNow())->toBe(['rows' => [], 'error' => '22P02']);
        app(RlsSession::class)->set($new);
        expect(tenantsSeenNow())->toBe(['rows' => [$new], 'error' => null]);
    } finally {
        dropSlowTenantWrite();
        cleanupTenants([$old, $new]);
    }
});

it('only a write of the company inside a transaction costs a statement, and it costs one', function (): void {
    [$old, $new] = [createTenant()->identifier(), createTenant()->identifier()];
    commitFixtures();
    $db = DB::connection('pgsql');
    $asked = [];
    DB::listen(static function ($event) use (&$asked): void {
        $asked[] = $event->connectionName;
    });
    $around = function (string $connection, bool $write, bool $commit) use (&$asked, $new): int {
        $db = DB::connection($connection);
        $db->beginTransaction();
        if ($write) {
            bindTenant($new);
        }
        $commit ? $db->commit() : $db->rollBack();
        $asked = [];
        $db->select('SELECT 1');
        $db->select('SELECT 1');

        return count($asked) - 2;
    };
    try {
        bindTenant($old);
        expect($around('pgsql', write: false, commit: false))->toBe(0)
            ->and($around('pgsql', write: false, commit: true))->toBe(0)
            ->and($around('pgsql', write: true, commit: false))->toBe(1)
            ->and($around('pgsql', write: true, commit: true))->toBe(1)
            ->and($around('pgsql', write: false, commit: false))->toBe(0)
            // The platform connection carries no company, and gets none.
            ->and($around('pgsql_platform', write: false, commit: false))->toBe(0)
            ->and(DB::connection('pgsql_platform')->scalar("SELECT coalesce(current_setting('app.tenant_id', true), '')"))->toBe('');
    } finally {
        cleanupTenants([$old, $new]);
    }
});
