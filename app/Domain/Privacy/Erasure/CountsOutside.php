<?php

declare(strict_types=1);

namespace App\Domain\Privacy\Erasure;

/**
 * A hook that asks a service outside the database, which can be away. The review then says "not
 * known now" for those kinds and can be read and decided; the run itself never goes on without
 * the answer (ErasureRunner calls `count` and lets it fail).
 */
interface CountsOutside extends ErasureHook
{
    /** @return list<string> the kinds that only the outside service can count */
    public function outside(): array;

    /** @return array<string, int> the other kinds of this hook */
    public function countInside(ErasureScope $scope): array;
}
