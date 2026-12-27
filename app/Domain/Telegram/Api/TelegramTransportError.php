<?php

declare(strict_types=1);

namespace App\Domain\Telegram\Api;

use RuntimeException;

/**
 * Telegram could not be reached (network, proxy, TLS, undecodable body).
 *
 * Deliberately NOT constructed with `previous`: Guzzle exceptions carry the
 * request URL, and a Telegram request URL contains the token (T-07). The
 * original failure class and a token-scrubbed summary travel as strings.
 *
 * `mayHaveArrived` is the one fact a sender needs (ADR 0025): false when the request
 * provably never left (refused, no tunnel, no TLS), true when it did and the answer was
 * lost — Telegram may have acted on it.
 */
final class TelegramTransportError extends RuntimeException
{
    private function __construct(
        public readonly string $method,
        public readonly string $failureClass,
        string $summary,
        public readonly bool $mayHaveArrived,
    ) {
        parent::__construct(sprintf('Telegram %s unreachable (%s): %s', $method, $failureClass, $summary));
    }

    public static function forMethod(string $method, string $failureClass, string $summary, bool $mayHaveArrived = false): self
    {
        return new self($method, $failureClass, $summary, $mayHaveArrived);
    }
}
