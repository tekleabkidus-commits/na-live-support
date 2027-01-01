<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Adapters;

/** Capability extension (Doc 04 FR-22 "within channel limits", ADR 0084): how long a sent message can be changed or taken back. */
interface LimitsRevisions
{
    public function revisableForSeconds(): int;
}
