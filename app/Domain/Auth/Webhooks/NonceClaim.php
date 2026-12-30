<?php

declare(strict_types=1);

namespace App\Domain\Auth\Webhooks;

/** What ReplayGuard knows about a message that arrives (Doc 02 FR-24). */
enum NonceClaim
{
    /** Never seen in the window: go on. */
    case First;

    /** Another request has it in hand, or died with it: not processed as far as anybody knows. */
    case Running;

    /** Processed: a replay. */
    case Taken;
}
