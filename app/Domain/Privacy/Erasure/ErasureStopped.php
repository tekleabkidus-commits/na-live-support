<?php

declare(strict_types=1);

namespace App\Domain\Privacy\Erasure;

use RuntimeException;

/** Something that a person has to settle came after the approval. Trying again would not help. */
final class ErasureStopped extends RuntimeException
{
    /** A legal hold that nobody has decided about covers what is being erased. */
    public const HOLD = 'HOLD';

    /** A ticket of this customer was opened. */
    public const TICKET = 'TICKET';

    public function __construct(public readonly string $why)
    {
        parent::__construct('the erasure waits for a person: '.$why);
    }
}
