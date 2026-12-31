<?php

declare(strict_types=1);

namespace App\Support\Database;

use Illuminate\Database\PostgresConnection;
use PDO;
use Throwable;

/**
 * A transaction never starts on a session that is known to be dead (ADR 0052).
 *
 * The framework takes a new session when a QUERY says "no connection". BEGIN does not get that far: for a dead
 * session PDO answers "There is already an active transaction", which the framework does not take for a lost
 * connection. A program that asks nothing outside a transaction then stayed broken until it was started again.
 *
 * And a transaction ends with its session: when the ROLLBACK is the first to meet the dead line, the framework kept
 * its count, and every later call failed because it seemed to be inside a transaction still.
 *
 * Asking PDO for the state sends nothing to the server. Nothing is repeated here.
 */
final class RenewingPostgresConnection extends PostgresConnection
{
    /** PDO's word for the client library's CONNECTION_BAD. */
    private const DEAD = 'Bad connection.';

    protected function createTransaction(): void
    {
        $session = $this->getRawPdo();

        if ($this->transactions === 0 && self::isDead($session)) {
            $this->disconnect();
        }

        parent::createTransaction();
    }

    /**
     * Only the ROLLBACK of the whole transaction ends the count. After one of a savepoint the outer work must still
     * fail: otherwise its next write would be saved alone, on a new session.
     *
     * @param  int  $toLevel
     */
    protected function performRollBack($toLevel): void
    {
        try {
            parent::performRollBack($toLevel);
        } catch (Throwable $e) {
            if ($toLevel === 0 && self::isDead($this->getRawPdo())) {
                $this->transactions = 0;
                $this->transactionsManager?->rollback((string) $this->getName(), 0); // what waited for the commit is forgotten
            }

            throw $e;
        }
    }

    private static function isDead(mixed $session): bool
    {
        return $session instanceof PDO && $session->getAttribute(PDO::ATTR_CONNECTION_STATUS) === self::DEAD;
    }
}
