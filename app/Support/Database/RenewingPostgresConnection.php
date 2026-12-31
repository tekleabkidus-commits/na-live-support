<?php

declare(strict_types=1);

namespace App\Support\Database;

use Illuminate\Database\PostgresConnection;
use PDO;

/**
 * A transaction never starts on a session that is known to be dead (ADR 0052).
 *
 * The framework takes a new session when a QUERY says "no connection". BEGIN does not get that far: for a dead
 * session PDO answers "There is already an active transaction", which the framework does not take for a lost
 * connection. A program that asks nothing outside a transaction then stayed broken until it was started again.
 *
 * Asking PDO for the state sends nothing to the server. Nothing is repeated here: no transaction has begun.
 */
final class RenewingPostgresConnection extends PostgresConnection
{
    /** PDO's word for the client library's CONNECTION_BAD. */
    private const DEAD = 'Bad connection.';

    protected function createTransaction(): void
    {
        $session = $this->getRawPdo();

        if ($this->transactions === 0 && $session instanceof PDO && $session->getAttribute(PDO::ATTR_CONNECTION_STATUS) === self::DEAD) {
            $this->disconnect();
        }

        parent::createTransaction();
    }
}
