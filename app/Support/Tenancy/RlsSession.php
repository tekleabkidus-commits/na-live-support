<?php

declare(strict_types=1);

namespace App\Support\Tenancy;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DetectsLostConnections;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PDO;
use Throwable;
use WeakMap;

/**
 * Sets and clears `app.tenant_id` on the database session (Doc 01 T-01 layer 2,
 * R-01, EC-01).
 *
 * This class is the single most dangerous piece of code in the project, and it is
 * worth being explicit about why.
 *
 * Every RLS policy reads `current_setting('app.tenant_id')`. That is a SESSION
 * variable, and under Octane a session is a long-lived PDO connection reused by
 * thousands of requests for different tenants. Set it and forget to clear it, and
 * the next request on that connection inherits the previous tenant's visibility —
 * with the application layer none the wiser, because Eloquent's scope would be
 * filtering for the *correct* tenant while the database silently permitted the
 * *previous* one. That is R-01, rated the highest-impact risk in Doc 01, and it
 * fails in the direction of showing one operator another operator's data.
 *
 * Three properties defend against it:
 *
 *   1. `set()` is called after resolution; `clear()` is called at request/job
 *      teardown in a `finally`, so an exception cannot skip it.
 *   2. `clear()` sets the value to the EMPTY STRING rather than resetting it.
 *      A subsequent query then fails with `invalid input syntax for type uuid`
 *      instead of returning rows. Fail-closed AND loud: a leak becomes a 500 on
 *      the request that leaked, not a silent cross-tenant read weeks later.
 *   3. Reconnection is handled: if PDO drops and re-establishes mid-request the
 *      variable is gone, and TenancyServiceProvider re-applies it on the
 *      ConnectionEstablished event. Without that, a reconnect would produce the
 *      loud failure in (2) on a perfectly legitimate request.
 *
 * `set_config(..., false)` — not `true` — because `true` scopes the value to the
 * current TRANSACTION. Most work here happens outside an explicit transaction, and
 * a transaction-local value would evaporate at the first commit, mid-request.
 *
 * EC-01's test asserts a fresh connection sees this empty. Never "optimise" the
 * clear away because the next request will set it anyway: the window between
 * teardown and the next resolution is precisely where a leak lives.
 *
 * WHAT THE SESSION HOLDS WHEN A WRITE GOES WRONG (N-01; tests/Integration/TenantWriteFailsUnderALockTest):
 *   - the connection was lost, or cannot be emptied: it is given up, and the next query puts the
 *     company of the running work into a new session;
 *   - the connection lives: it is kept, with its locks, and names no company until the next good write;
 *   - inside a transaction: when the transaction has ended, the company that is BOUND THEN is
 *     written, before anything else is asked. It is not the company of the failed write: the work
 *     that wanted that one may be over by then.
 *
 * A session that names NO company: most policies read `current_setting('app.tenant_id')`, and a query fails. Twelve
 * tables read it with `true` (missing is allowed): the four side tables of `widgets` (not `widgets` itself),
 * `vault_secrets` and the seven SMS tables. There a NEW session gives no rows and NO error, and one that clear() has
 * emptied fails like the others. Nobody else's row is seen in either case.
 */
final class RlsSession
{
    use DetectsLostConnections;

    /**
     * The RLS session variable. Named in one place because the policies in
     * database/migrations/*_enable_row_level_security.php spell the same string,
     * and tests/Isolation/RlsCoverageTest.php asserts the two agree.
     */
    public const VARIABLE = 'app.tenant_id';

    /** PostgreSQL: "current transaction is aborted" */
    private const BROKEN_TRANSACTION = '25P02';

    /** @var array<int, true> connections (by object id) on which a set or clear is running */
    private array $applying = [];

    /** @var WeakMap<Connection, int> the transaction level of the last write made inside a transaction */
    private WeakMap $writtenInTransaction;

    /** @var WeakMap<Connection, true> connections that ask putBackAfterTransaction() before each query */
    private WeakMap $watched;

    /** @var WeakMap<Connection, true> connections whose session may name a company */
    private WeakMap $mayName;

    public function __construct()
    {
        $this->mayName = new WeakMap;
        $this->writtenInTransaction = new WeakMap;
        $this->watched = new WeakMap;
    }

    public function set(string $tenantId, ?ConnectionInterface $connection = null): void
    {
        $this->apply($tenantId, $connection);
    }

    /**
     * Clear the variable, leaving it DEFINED-BUT-EMPTY (see the class docblock).
     */
    public function clear(?ConnectionInterface $connection = null): void
    {
        $this->apply('', $connection);
    }

    /**
     * May this session name a company? Every write of the variable goes through this class
     * (tests/Isolation/OctaneWorkerTenantTest), so a session it wrote no company into, or emptied again
     * outside a transaction, names none: nobody has to ask the database, which can be away and silent.
     * In doubt the answer is yes, and a transaction that is still open is a doubt.
     */
    public function mayName(Connection $connection): bool
    {
        return isset($this->mayName[$connection]) || $connection->transactionLevel() > 0;
    }

    /**
     * Give the session up. A session that is gone names nobody, and the next query makes a new one. A
     * transaction that was left open in it ends there, and the framework forgets what was to be done after
     * its commit.
     *
     * Without a transaction the database is not asked anything. WITH one it is: PHP sends ROLLBACK before it
     * drops the connection, and waits for the answer. A dead line ends that wait after about 20 seconds
     * (ADR 0052). When the line lives and the database says nothing, nothing here ends it (measured: still waiting after
     * 280 seconds). It happens once, in the first request after the one that left the transaction open.
     */
    public function giveUp(Connection $connection): void
    {
        $connection->disconnect();
        unset($this->mayName[$connection], $this->writtenInTransaction[$connection]);
    }

    /**
     * Read the variable back, as the database sees it.
     *
     * Uses the missing_ok form so a genuinely unset variable reads as null rather
     * than raising — this is the diagnostic path, and a diagnostic that throws
     * cannot report the state it was asked about. The POLICIES use the strict
     * form on purpose (see the RLS migration).
     */
    public function current(?ConnectionInterface $connection = null): ?string
    {
        $connection ??= DB::connection();

        /** @var array<int, object{value: string|null}> $rows */
        $rows = $connection->select(sprintf("SELECT current_setting('%s', true) AS value", self::VARIABLE));

        return $rows[0]->value ?? null;
    }

    /**
     * Writes the value, and never starts a write inside a running one.
     *
     * The framework makes a lost connection again in the middle of a statement and
     * announces the new one (ConnectionEstablished); the listener that puts the tenant
     * back calls set() from there. When the interrupted statement IS this write, the
     * framework runs that same statement once more on the new connection: the value
     * lands there, and a second write from inside the first must not be started.
     */
    private function apply(string $value, ?ConnectionInterface $connection): void
    {
        $connection ??= DB::connection();
        $key = spl_object_id($connection);

        // A write is running on this connection; it will be repeated on the new one.
        if (isset($this->applying[$key])) {
            return;
        }

        $this->applying[$key] = true;
        if ($connection instanceof Connection) {
            $this->remember($connection);
            if ($value !== '') {
                $this->mayName[$connection] = true;
            }
        }

        try {
            // Bound as a parameter, never interpolated: this value arrives from
            // resolution and interpolating it would be an injection point into the
            // one statement that decides what every other statement can see.
            $connection->statement(sprintf("SELECT set_config('%s', ?, false)", self::VARIABLE), [$value]);
            if ($value === '' && $connection instanceof Connection && $connection->transactionLevel() === 0) {
                unset($this->mayName[$connection]);
            }
        } catch (Throwable $e) {
            // The value could not be written, and the session must not go on with the company
            // it had before (N-01). Inside a transaction no statement works any more; there the
            // write is made again when the transaction has ended (putBackAfterTransaction).
            if ($connection instanceof Connection && $connection->transactionLevel() === 0 && ! $this->leavesNoOldTenant($connection, $value, $e)) {
                $connection->disconnect();
            }

            throw $e;
        } finally {
            unset($this->applying[$key]);
        }
    }

    /**
     * PostgreSQL takes a write back when the transaction (or the savepoint) it was made in is
     * rolled back: the session then carries the company from BEFORE. So a write inside a
     * transaction is remembered with its level, and the connection asks before each query and
     * before each new transaction whether that level has ended.
     */
    private function remember(Connection $connection): void
    {
        if ($connection->transactionLevel() === 0) {
            unset($this->writtenInTransaction[$connection]);

            return;
        }

        $this->writtenInTransaction[$connection] = $connection->transactionLevel();

        if (! isset($this->watched[$connection])) {
            $this->watched[$connection] = true;
            $connection->beforeExecuting(function (string $query, array $bindings, Connection $connection): void {
                $this->putBackAfterTransaction($connection);
            });
            $connection->beforeStartingTransaction(function (Connection $connection): void {
                $this->putBackAfterTransaction($connection);
            });
        }
    }

    /**
     * The level of the last write has ended, in whatever way (rollback, savepoint, a commit that
     * failed): the company bound now is written, or nobody, before anything else is asked. The
     * session is right again also when the write of a door had failed and the door was left since.
     */
    private function putBackAfterTransaction(Connection $connection): void
    {
        $level = $this->writtenInTransaction[$connection] ?? null;

        if ($level === null || $connection->transactionLevel() >= $level || isset($this->applying[spl_object_id($connection)])) {
            return;
        }

        try {
            // app(), as in TenancyServiceProvider: on a web worker the bound company is in the clone that serves.
            $this->apply(app(TenantContext::class)->tenantIdOrNull() ?? '', $connection);
        } catch (QueryException $e) {
            // The transaction around it is broken already, so what the caller asks now fails as well:
            // that error is the one to show. The write is remembered for the end of that transaction.
            if ($connection->transactionLevel() === 0 || (string) $e->getCode() !== self::BROKEN_TRANSACTION) {
                throw $e;
            }
        }
    }

    /**
     * After a failed write: is this session free of an old company?
     *
     * A session that lives is kept, because its locks live with it, and is emptied: row level
     * security then refuses every read until the next good write. It is asked on the raw
     * connection, so that the framework does not make a new one in between.
     *
     * False = the session is gone, was never opened, or cannot be emptied. It is then dropped;
     * the next query makes a new one through ConnectionEstablished, where the tenant of the
     * running work is put back. Isolation goes before the lock.
     */
    private function leavesNoOldTenant(Connection $connection, string $wanted, Throwable $error): bool
    {
        $session = $connection->getRawPdo();

        // The framework's own question. A lost connection is dropped also when the framework has a
        // new session already: that one names no company, and the next query must put it there.
        if ($this->causedByLostConnection($error) || ! $session instanceof PDO) {
            return false;
        }

        try {
            $current = $session->query(sprintf("SELECT current_setting('%s', true)", self::VARIABLE));

            // It carries the wanted company already: this is no old one.
            if ($current !== false && $current->fetchColumn() === $wanted) {
                return true;
            }

            return $session->query(sprintf("SELECT set_config('%s', '', false)", self::VARIABLE)) !== false;
        } catch (Throwable) {
            return false; // the error of the write itself is the one the caller gets
        }
    }
}
