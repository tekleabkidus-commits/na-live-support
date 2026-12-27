<?php

declare(strict_types=1);

namespace App\Support\Egress;

use GuzzleHttp\Exception\ConnectException;
use Psr\Http\Message\RequestInterface;

/**
 * The address is not on the list, so no connection was opened (ADR 0030).
 *
 * A ConnectException on purpose: every caller already handles "could not connect", and
 * the handler context says truthfully that nothing left — so the Telegram lane may retry
 * without risking a double message (ADR 0025). The message names the host only: a path
 * can hold a bot token (Doc 05 T-07).
 */
final class EgressRefused extends ConnectException
{
    public static function for(RequestInterface $request, string $why): self
    {
        return new self(
            sprintf('outgoing request to "%s" refused: %s (ADR 0030)', $request->getUri()->getHost(), $why),
            $request,
            null,
            ['pretransfer_time' => 0.0, 'size_upload' => 0.0],
        );
    }
}
