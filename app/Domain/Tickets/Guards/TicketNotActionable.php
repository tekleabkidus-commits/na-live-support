<?php

declare(strict_types=1);

namespace App\Domain\Tickets\Guards;

use DomainException;

/**
 * The bound MoveGuard refused the act. ONE neutral answer, on purpose: it carries no reason,
 * and every door turns it into the same answer it gives for a ticket the actor may not act on
 * (the 404 pattern, C-10) — a refusal must never tell the actor WHY this ticket is held.
 */
final class TicketNotActionable extends DomainException
{
    public function __construct()
    {
        parent::__construct('not found');
    }
}
