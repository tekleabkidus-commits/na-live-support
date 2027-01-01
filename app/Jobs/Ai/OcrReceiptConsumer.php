<?php

declare(strict_types=1);

namespace App\Jobs\Ai;

use App\Domain\Ai\Media\MediaReader;

/**
 * FR-05's receipt half: a durable consumer of media.needs_ocr. The amount, the currency, the reference, the time and
 * the method, each with its confidence, land on the item as ocr_ref: for the answer, the Copilot and the handoff
 * packet, where a person checks them (EC-03).
 *
 * FS-03 and C-09: see MediaReader. An outage is thrown, so the queue tries again.
 */
final class OcrReceiptConsumer extends MediaHookConsumer
{
    public function handle(MediaReader $reader): void
    {
        $file = $this->mediaContext('media.needs_ocr');
        if ($file !== null) {
            $reader->photo(...$file);
        }
    }
}
