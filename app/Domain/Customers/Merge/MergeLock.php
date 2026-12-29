<?php

declare(strict_types=1);

namespace App\Domain\Customers\Merge;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * One merge or undo at a time for a profile. A merge commits in chunks (T-03), so no transaction covers it
 * from start to end; without this, a second one could plan with data the first is still moving, and the
 * chain law (MergePlan) would be asked too early.
 *
 * A session lock, like the lane workers' (LanesWork; no connection pooler, ADR 0027): the database drops it
 * by itself when the process dies.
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
                    throw new InvalidArgumentException((string) __('customers.merge.running'));
                }
                $held[] = $id;
            }

            return $work();
        } finally {
            foreach ($held as $id) {
                DB::selectOne('SELECT pg_advisory_unlock(?, hashtext(?))', [self::NAMESPACE, $id]);
            }
        }
    }
}
