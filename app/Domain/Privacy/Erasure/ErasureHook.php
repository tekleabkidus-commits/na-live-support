<?php

declare(strict_types=1);

namespace App\Domain\Privacy\Erasure;

/**
 * What a module knows about erasing a customer from its own tables (Doc 17 T-05).
 *
 * The engine counts, calls erase() again and again until nothing is left, and counts once more.
 * A hook therefore never remembers how far it came: count() and erase() look at the rows, so a
 * run that dies in the middle goes on where the rows say.
 */
interface ErasureHook
{
    /** The name of the stage (`privacy.stage.*`). */
    public function stage(): string;

    /** @return array<string, int> what is still there, by class (`privacy.class.*`) */
    public function count(ErasureScope $scope): array;

    /** Erases at most about $limit rows. @return int how many; 0 = nothing is left */
    public function erase(ErasureScope $scope, int $limit): int;
}
