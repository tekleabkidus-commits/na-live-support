<?php

declare(strict_types=1);

namespace App\Support\Database;

use RuntimeException;

/** Safe to print: it holds a step name and a reason, never SQL and never a password. */
final class RoleProvisioningFailed extends RuntimeException
{
    public function __construct(public readonly string $step, public readonly string $reason)
    {
        parent::__construct("{$step}: {$reason}");
    }
}
