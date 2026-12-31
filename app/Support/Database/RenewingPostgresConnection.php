<?php

declare(strict_types=1);

namespace App\Support\Database;

use Closure;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\QueryException;
use PDO;
use PDOException;
use Throwable;

/**
 * A transaction never starts on a session that is known to be dead, it ends as a whole with its session (ADR 0052),
 * and it is told as done only when the server took it (ADR 0055).
 *
 * The framework takes a new session when a QUERY says "no connection". BEGIN does not get that far: for a dead
 * session PDO answers "There is already an active transaction", which the framework does not take for a lost
 * connection. A program that asks nothing outside a transaction then stayed broken until it was started again.
 *
 * When the ROLLBACK is the first to meet the dead line, the framework kept its count, and every later call failed
 * because it seemed to be inside a transaction still.
 *
 * Asking PDO for the state sends nothing to the server. Nothing is repeated here.
 */
final class RenewingPostgresConnection extends PostgresConnection
{
    /** PDO's word for the client library's CONNECTION_BAD. */
    private const DEAD = 'Bad connection.';

    /** A question failed since the transaction began. It says nothing yet: a savepoint may have made it good. */
    private bool $failedInside = false;

    /**
     * After a failed question PostgreSQL answers COMMIT with a silent ROLLBACK, and PDO tells nobody. When the code
     * inside caught the error and asked nothing more, the caller was told "done", nothing was saved, and what waited
     * for the commit ran (ADR 0055). So after a failure the server is asked once at the end of the transaction,
     * an inner one too: there the error goes back to the savepoint and is heard where it belongs.
     *
     * @template TReturn
     *
     * @param  Closure(static): TReturn  $callback
     * @param  int<1, max>  $attempts
     * @return TReturn
     */
    public function transaction(Closure $callback, $attempts = 1): mixed
    {
        return parent::transaction(function () use ($callback): mixed {
            $result = $callback($this);
            $this->mustStillLive();

            return $result;
        }, $attempts);
    }

    /** A commit that fails has ended its level, as with the framework: the caller need not roll back. */
    public function commit(): void
    {
        try {
            $this->mustStillLive();
        } catch (PDOException $e) {
            $this->rollBack();

            throw $e;
        }

        parent::commit();
    }

    /** Asked on the session itself: no listener and no second try comes in between. */
    private function mustStillLive(): void
    {
        if ($this->failedInside && $this->transactions > 0) {
            $this->getPdo()->query('SELECT 1');
        }
    }

    /**
     * @param  string  $query
     * @param  array<array-key, mixed>  $bindings
     */
    protected function handleQueryException(QueryException $e, $query, $bindings, Closure $callback): mixed
    {
        $this->failedInside = $this->transactions > 0;

        return parent::handleQueryException($e, $query, $bindings, $callback);
    }

    protected function createTransaction(): void
    {
        $session = $this->getRawPdo();

        if ($this->transactions === 0) {
            $this->failedInside = false;
            if (self::isDead($session)) {
                $this->disconnect();
            }
        }

        parent::createTransaction();
    }

    /**
     * The session is gone, and with it all that the transaction wrote. The framework forgot then that it was inside
     * one, also when only an inner transaction (a savepoint) was rolled back: when the code around caught that error,
     * its next write was saved alone on a new session, and the outer transaction was told as done.
     *
     * So only the level that is rolled back ends here. The outer one keeps its count, and with it its dead session:
     * its next question and its COMMIT fail, until its own ROLLBACK ends the count.
     *
     * @param  int  $toLevel
     */
    protected function performRollBack($toLevel): void
    {
        try {
            parent::performRollBack($toLevel);
        } catch (Throwable $e) {
            if (self::isDead($this->getRawPdo())) {
                $this->endsAt($toLevel);
            }

            throw $e;
        }
    }

    /** The framework's own answer is to set the count to 0 at once, on every level. */
    protected function handleRollBackException(Throwable $e): void
    {
        if (self::isDead($this->getRawPdo())) {
            throw $e;
        }

        parent::handleRollBackException($e);
    }

    /**
     * The COMMIT failed with the session: what waited for it is forgotten at once, not with the next connection.
     * Otherwise work that is queued now would wait for this transaction too, and be forgotten with it.
     *
     * @param  int  $currentAttempt
     * @param  int  $maxAttempts
     */
    protected function handleCommitTransactionException(Throwable $e, $currentAttempt, $maxAttempts): void
    {
        if (self::isDead($this->getRawPdo())) {
            $this->endsAt(0);

            throw $e;
        }

        parent::handleCommitTransactionException($e, $currentAttempt, $maxAttempts);
    }

    /** The count, and what waited for the commit. */
    private function endsAt(int $level): void
    {
        $this->transactions = $level;
        $this->transactionsManager?->rollback((string) $this->getName(), $level);
    }

    private static function isDead(mixed $session): bool
    {
        return $session instanceof PDO && $session->getAttribute(PDO::ATTR_CONNECTION_STATUS) === self::DEAD;
    }
}
