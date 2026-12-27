<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Adapters;

/**
 * Capability extension (ADR 0025): the channel's own way of cutting a text longer than its
 * `max_text` into messages it accepts (Doc 05 FR-16). ComposeOutbound turns each part into
 * its own message in the conversation's lane; the adapter only decides where to cut.
 */
interface SplitsLongText
{
    /**
     * @param  string  $language  the language of the text, for the "part i/n" annotation
     * @return list<string> the parts in sending order; a text that fits comes back alone, unchanged
     */
    public function splitText(string $text, string $language): array;
}
