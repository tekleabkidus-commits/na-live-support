<?php

declare(strict_types=1);

namespace App\Domain\Inbox\ReadModels;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * One worker at a time reads the truth of a ticket and writes it into the lists.
 *
 * A Postgres session lock, as MergeLock and `lanes:work` use (no connection pooler, ADR 0027):
 * the row stays visible BEFORE the pages are told, and the database drops the lock by itself
 * when the process dies. Unlike those, the second one WAITS: its answer is the newer one.
 *
 * The wait is short. A lost connection can keep a lock for a long time, and one ticket must
 * not stop every list: after WAIT_MS the work is done without the lock, and the log says so.
 */
final class ListLock
{
    private const WAIT_MS = 2000;

    private const LOCK_NOT_AVAILABLE = '55P03';

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function hold(int $namespace, string $id, Closure $work): mixed
    {
        $held = self::take($namespace, $id);
        try {
            return $work();
        } finally {
            try {
                if ($held) {
                    DB::selectOne('SELECT pg_advisory_unlock(?, hashtext(?))', [$namespace, $id]);
                }
            } catch (QueryException) {
                // The work left its transaction broken; its own error is the one to show (as MergeLock).
            }
        }
    }

    private static function take(int $namespace, string $id): bool
    {
        try {
            // One round trip: the wait gets its limit, and the connection its own limit back.
            DB::selectOne(
                "SELECT set_config('lock_timeout', ?, false), pg_advisory_lock(?, hashtext(?)), set_config('lock_timeout', was.value, false)
                   FROM (SELECT current_setting('lock_timeout') AS value OFFSET 0) AS was",
                [self::WAIT_MS.'ms', $namespace, $id],
            );

            return true;
        } catch (QueryException $e) {
            if ($e->getCode() !== self::LOCK_NOT_AVAILABLE || DB::transactionLevel() > 0) {
                throw $e;
            }
            Log::warning('inbox: the list lock was not free in time; the lists are written without it', ['lock' => dechex($namespace), 'id' => $id]);

            return false;
        }
    }
}
