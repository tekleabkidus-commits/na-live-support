<?php

declare(strict_types=1);

namespace App\Domain\Audit\Anchors;

/** A place outside this system that keeps the daily seals (Doc 17 FR-12, T-04, SEC-05). */
interface AnchorDriver
{
    /**
     * Write one seal. It must be harmless to write the same seal twice.
     *
     * @param  array{tenant: string, day: string, seal_hash: string}  $seal
     * @return string where it can be found there
     */
    public function write(array $seal): string;
}
