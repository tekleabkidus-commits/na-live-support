<?php

declare(strict_types=1);

namespace App\Domain\Modules;

use DomainException;

/** A flip that was not carried out, with the reason as a stable word and what the person must see. */
final class SwitchRefused extends DomainException
{
    /** @param list<string> $modules */
    public function __construct(public readonly string $reason, public readonly array $modules = [])
    {
        parent::__construct($reason);
    }
}
