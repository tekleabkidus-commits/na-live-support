<?php

declare(strict_types=1);

namespace App\Domain\Tickets\Guards;

use DomainException;

/**
 * The bound MoveGuard refused the act. ONE neutral answer, on purpose: it carries no reason.
 * The HTTP doors turn it into 409 operation_refused with one sentence; a group action into a
 * failed item; a rule action into `failed` (Doc 08 BR-03, ADR 0038).
 */
final class TicketNotActionable extends DomainException
{
    public function __construct()
    {
        parent::__construct('not found');
    }
}
