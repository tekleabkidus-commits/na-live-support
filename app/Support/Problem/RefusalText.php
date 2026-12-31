<?php

declare(strict_types=1);

namespace App\Support\Problem;

use PDOException;
use RedisException;
use RuntimeException;

/**
 * The text of a refusal, for the person who asked (C-04).
 *
 * Our own refusals are RuntimeExceptions, and so are the errors of the database and of the cache. Their text is never
 * an answer: it holds the question with its values. They go on, and end like at every other door: "Server Error",
 * without the text, and with the error in the log.
 */
final class RefusalText
{
    public static function of(RuntimeException $e): string
    {
        if ($e instanceof PDOException || $e instanceof RedisException) {
            throw $e;
        }

        return $e->getMessage();
    }
}
