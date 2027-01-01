<?php

declare(strict_types=1);

namespace App\Domain\Telegram\Api;

/** A parameter of a Bot API call that is a file: the call then goes out as multipart, the bytes streamed. */
final class TelegramFile
{
    /** @param resource $stream */
    public function __construct(
        public readonly mixed $stream,
        public readonly string $name,
        public readonly string $mime,
    ) {}
}
