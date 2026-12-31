<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Inbound;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * One worker at a time decides what happens to a customer's message.
 *
 * The decision ("classify, then answer or hand off") can be asked for twice: the relay
 * may queue a consumer again (ADR 0037), the queue redelivers, and the ticketless sweep
 * sends a message through the door again. Each asker first looks whether the message
 * is already decided (C-09) — but two that look in the same moment both see "not yet".
 * This lock closes that moment: the second one does not start.
 *
 * A Postgres session lock, as `lanes:work` uses for a tenant: nothing to expire, nothing
 * in a cache that can be lost, and it dies with the connection of a killed worker.
 */
final class MessageTurnLock
{
    /** Advisory-lock namespace: "clfy" in ASCII; the second key is the message. */
    public const NAMESPACE = 0x636C6679;

    /**
     * @param  string  $messageId  what is locked: a message, or with a $namespace of its own a part of it
     * @return bool false = another worker is at it right now; nothing was run
     */
    public static function run(string $messageId, Closure $work, int $namespace = self::NAMESPACE): bool
    {
        /** @var object{locked: bool} $row */
        $row = DB::selectOne('SELECT pg_try_advisory_lock(?, hashtext(?)) AS locked', [$namespace, $messageId]);

        if (! $row->locked) {
            return false;
        }

        try {
            $work();
        } finally {
            try {
                DB::selectOne('SELECT pg_advisory_unlock(?, hashtext(?))', [$namespace, $messageId]);
            } catch (QueryException) {
                // The work left its transaction broken; its own error is the one to show.
                // The lock then ends with this worker's connection.
            }
        }

        return true;
    }
}
