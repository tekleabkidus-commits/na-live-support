<?php

declare(strict_types=1);

namespace App\Support\Operations;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Can the platform save something? A row is written with the platform's own login and always taken
 * back. The table is the framework's `cache`: an ordinary one, so it is refused when the database
 * can only be read, and an empty one, because our cache is Redis. It holds no company and no person.
 */
final class WriteProbe
{
    /** Only when the file of the table must grow does a full disk refuse the row. */
    private const GROWTH = 80_000;

    /** One small row. */
    public static function small(): void
    {
        self::takenBack(static fn () => self::insert(1));
    }

    /**
     * So many rows that the file grows. Mostly one: more only when Postgres has cleaned up inside
     * the file and kept the space, which is then used first. The space is finite, so this ends.
     */
    public static function big(): void
    {
        self::takenBack(static function (): void {
            $before = self::size();
            do {
                self::insert(100_000);
            } while (self::size() - $before < self::GROWTH);
        });
    }

    /** @param callable(): void $write */
    private static function takenBack(callable $write): void
    {
        DB::connection()->beginTransaction();
        try {
            $write();
        } finally {
            DB::connection()->rollBack();
        }
    }

    private static function insert(int $bytes): void
    {
        // Random, or Postgres would make it small.
        DB::insert('INSERT INTO cache (key, value, expiration) VALUES (?, ?, 0)', ['platform:doctor:'.Str::random(12), Str::random($bytes)]);
    }

    private static function size(): int
    {
        $size = DB::scalar("SELECT pg_total_relation_size('cache')");

        return is_numeric($size) ? (int) $size : 0;
    }
}
