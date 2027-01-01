<?php

declare(strict_types=1);

namespace App\Domain\Ai\Providers;

/** A driver that writes down a voice message (FR-01 transcribe_voice, ADR 0088). */
interface TranscribesAudio
{
    /**
     * @param  array<string, mixed>  $payload  `model`, and `file` = {name, label, bytes}; the label is what the
     *                                         fixtures-only guard reads, because sound carries no tag
     */
    public function transcribe(array $payload): ProviderResponse;
}
