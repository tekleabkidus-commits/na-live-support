<?php

declare(strict_types=1);

namespace App\Domain\Ai\Providers;

use RuntimeException;
use Throwable;

/**
 * T-01/FS-01: the whole fallback chain failed or sits tripped — DEGRADED
 * MODE. The caller maps this to the ladder (chatbot bypass-to-handoff,
 * Copilot degraded card, Supervisor pause — step 8); it never reaches a
 * customer as an error.
 */
final class AllProvidersExhausted extends RuntimeException
{
    /**
     * @param  bool  $switchedOff  the platform has AI switched off (EGRESS_OFF, ADR 0026): nothing
     *                             is broken and a retry cannot help. A job that started by itself
     *                             ends quietly on it; every other outage still fails visibly.
     */
    public function __construct(string $message, public readonly bool $switchedOff = false, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
