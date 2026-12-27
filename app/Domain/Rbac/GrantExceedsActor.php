<?php

declare(strict_types=1);

namespace App\Domain\Rbac;

use RuntimeException;

/**
 * ADR 0022: the acting person tried to hand out a role that is stronger than their own.
 */
final class GrantExceedsActor extends RuntimeException
{
    public function __construct(public readonly string $roleName)
    {
        parent::__construct(sprintf('Role "%s" grants more access than the acting user holds (ADR 0022).', $roleName));
    }
}
