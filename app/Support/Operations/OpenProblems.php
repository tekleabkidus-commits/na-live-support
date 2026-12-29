<?php

declare(strict_types=1);

namespace App\Support\Operations;

use Closure;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * The problems somebody has been told about, so that nobody is told every minute.
 *
 * Kept in both caches. The live queue cache does not keep its data over a restart, the fast
 * cache may throw entries away, and either can be the very thing that is broken. A problem is
 * forgotten only when both have lost it. Then it is told once more, and no "solved" can be sent
 * for something nobody was told about: forgetting is always on the safe side.
 */
final class OpenProblems
{
    private const KEY = 'platform:alerts:open';

    private const STORES = ['durable', 'volatile'];

    private const KEEP_SECONDS = 30 * 86400;

    /** @return list<string> names of checks */
    public function all(): array
    {
        $names = [];
        $this->inEachStore(function (string $store) use (&$names): void {
            $found = Redis::connection($store)->command('hkeys', [self::KEY]);
            $names = [...$names, ...array_filter(is_array($found) ? $found : [], is_string(...))];
        });

        return array_values(array_unique($names));
    }

    /** @param list<string> $names */
    public function open(array $names): void
    {
        $this->inEachStore(static function (string $store) use ($names): void {
            foreach ($names as $name) {
                Redis::connection($store)->command('hset', [self::KEY, $name, '1']);
            }
            Redis::connection($store)->command('expire', [self::KEY, self::KEEP_SECONDS]);
        });
    }

    /** @param list<string> $names */
    public function close(array $names): void
    {
        $this->inEachStore(static function (string $store) use ($names): void {
            foreach ($names as $name) {
                Redis::connection($store)->command('hdel', [self::KEY, $name]);
            }
        });
    }

    /**
     * One store is enough. With neither, the memory is gone and the caller must not guess.
     *
     * @param  Closure(string): void  $work
     */
    private function inEachStore(Closure $work): void
    {
        $lost = null;
        $worked = false;
        foreach (self::STORES as $store) {
            try {
                $work($store);
                $worked = true;
            } catch (Throwable $e) {
                $lost = $e;
            }
        }
        if (! $worked && $lost !== null) {
            throw $lost;
        }
    }
}
