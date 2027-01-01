<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Adapters;

/**
 * Capability extension (ADR 0083): a channel with rules of its own for files. Without it the core uses
 * `mediaTypes` and `maxText` of {@see Capabilities} alone.
 */
interface CarriesFiles
{
    /** The longest text that can go under a file, counted as the channel counts it. */
    public function captionFits(string $caption): bool;

    /** The largest file the channel takes, in bytes. */
    public function maxFileBytes(): int;

    /** As what the channel shows this file best: a photo that is too large for a photo is a document. */
    public function kindOfFile(string $mime, int $bytes, ?int $width, ?int $height): DeliverableKind;
}
