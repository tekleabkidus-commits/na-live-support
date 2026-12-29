<?php

declare(strict_types=1);

namespace App\Support\Operations;

use RuntimeException;

/** A sentence written for the owner. Only these messages are ever printed by `ops:doctor`. */
final class Finding extends RuntimeException
{
    private function __construct(string $message, public readonly bool $isProblem, public readonly bool $isOld = false, public readonly bool $isUnclear = false)
    {
        parent::__construct($message);
    }

    /** Something does not work, or is not safe. */
    public static function problem(string $message): self
    {
        return new self($message, true);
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
