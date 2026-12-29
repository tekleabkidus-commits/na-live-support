<?php

declare(strict_types=1);

namespace App\Support\Operations;

use RuntimeException;

/** A sentence written for the owner. Only these messages are ever printed by `ops:doctor`. */
final class Finding extends RuntimeException
{
    private function __construct(
        string $message,
        public readonly bool $isProblem,
        public readonly bool $isOld = false,
        public readonly bool $isUnclear = false,
        public readonly int $mark = 0,
        public readonly ?string $amharic = null,
        public readonly bool $isCount = false,
    ) {
        parent::__construct($message);
    }

    /**
     * Something does not work, or is not safe.
     *
     * @param  int  $mark  the time of the newest single thing it is about: a higher one is told
     *                     again, although the problem is open already
     * @param  string|null  $amharic  the same sentence, for the email
     * @param  int|null  $count  instead of a time, how many it is about: told again when that has become
     *                           much more (Alerts::isNews)
     */
    public static function problem(string $message, int $mark = 0, ?string $amharic = null, ?int $count = null): self
    {
        return new self($message, true, mark: $count ?? $mark, amharic: $amharic, isCount: $count !== null);
    }

    /** Worth knowing; the platform still works. */
    public static function warning(string $message): self
    {
        return new self($message, false);
    }

    /** Not repaired, only too old to call for help every day. Nobody may be told that it is solved. */
    public static function old(string $message): self
    {
        return new self($message, false, isOld: true);
    }

    /** Cannot be judged at this moment: nobody may be told that it started or that it is solved. */
    public static function unclear(string $message): self
    {
        return new self($message, false, isUnclear: true);
    }
}
