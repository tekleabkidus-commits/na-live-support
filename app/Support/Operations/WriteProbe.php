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
    /** The row becomes so big that the file of the table must grow: only then does a full disk refuse it. */
    public const BIG = 100_000;

    public static function run(int $bytes = 1): void
    {
        $connection = DB::connection();
        $connection->beginTransaction();
        try {
            // Random, or Postgres would make it small.
            $connection->insert('INSERT INTO cache (key, value, expiration) VALUES (?, ?, 0)', ['platform:doctor:'.Str::random(12), Str::random($bytes)]);
        } finally {
            $connection->rollBack();
        }
    }
}
