<?php

declare(strict_types=1);

namespace App\Support\Tenancy;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use PDO;
use Throwable;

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
 */
final class RlsSession
{
    /**
     * The RLS session variable. Named in one place because the policies in
     * database/migrations/*_enable_row_level_security.php spell the same string,
     * and tests/Isolation/RlsCoverageTest.php asserts the two agree.
     */
    public const VARIABLE = 'app.tenant_id';

    /** @var array<int, true> connections (by object id) on which a set or clear is running */
    private array $applying = [];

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

        try {
            // Bound as a parameter, never interpolated: this value arrives from
            // resolution and interpolating it would be an injection point into the
            // one statement that decides what every other statement can see.
            $connection->statement(sprintf("SELECT set_config('%s', ?, false)", self::VARIABLE), [$value]);
        } catch (Throwable $e) {
            // The value could not be written, and the session must not go on with the company
            // it had before (N-01). Inside a transaction nothing is done: the transaction owns
            // the connection, and no statement works in it any more.
            if ($connection instanceof Connection && $connection->transactionLevel() === 0 && ! $this->leavesNoOldTenant($connection, $value)) {
                $connection->disconnect();
            }

            throw $e;
        } finally {
            unset($this->applying[$key]);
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
    private function leavesNoOldTenant(Connection $connection, string $wanted): bool
    {
        $session = $connection->getRawPdo();

        if (! $session instanceof PDO) {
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
