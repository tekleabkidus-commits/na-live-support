<?php

declare(strict_types=1);

namespace App\Domain\Customers\Merge;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * One merge, undo or unlink at a time for a profile. The second one is refused at once, with a sentence for the
 * page, instead of waiting for the rows; and an undo and an unlink read before they lock any row.
 *
 * A session lock, like the lane workers' (LanesWork; no connection pooler, ADR 0027): the database drops it
 * by itself when the process dies or the connection is lost.
 */
final class MergeLock
{
    /** 'mrge' */
    private const NAMESPACE = 0x6D726765;

    /**
     * @template T
     *
     * @param  list<string>  $customerIds
     * @param  callable(): T  $work
     * @return T
     */
    public function hold(array $customerIds, callable $work): mixed
    {
        $held = [];
        try {
            foreach (array_unique(array_map(strtolower(...), $customerIds)) as $id) {
                /** @var object{locked: bool} $row */
                $row = DB::selectOne('SELECT pg_try_advisory_lock(?, hashtext(?)) AS locked', [self::NAMESPACE, $id]);
                if (! $row->locked) {
                    throw new MergeRunning;
                }
                $held[] = $id;
            }

            return $work();
        } finally {
            try {
                foreach ($held as $id) {
                    DB::selectOne('SELECT pg_advisory_unlock(?, hashtext(?))', [self::NAMESPACE, $id]);
                }
            } catch (QueryException) {
                // The work left its transaction broken; its own error is the one to show (as MessageTurnLock).
            }
        }
    }
}
