<?php

declare(strict_types=1);

namespace App\Jobs\Ai;

use App\Domain\Ai\Media\MediaReader;

/**
 * FR-05's voice half: a durable consumer of media.needs_transcript (Doc 04 T-05). The words land on the item as
 * transcript_ref, and the message gets its language from them.
 *
 * FS-03 and C-09: see MediaReader. An outage is thrown, so the queue tries again; until then the voice message plays
 * and has no transcript.
 */
final class TranscribeVoiceConsumer extends MediaHookConsumer
{
    public function handle(MediaReader $reader): void
    {
        $file = $this->mediaContext('media.needs_transcript');
        if ($file !== null) {
            $reader->voice(...$file);
        }
    }
}
