<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Adapters;

use App\Models\Conversation;

/**
 * Capability extension (ADR 0082): the operator's own words for "a person takes over" on this
 * endpoint (Doc 09 FR-12: "the customer receives the handoff template (Doc 05 FR-28)"). They
 * replace the platform's text; the customer never gets both.
 */
interface WordsHandoff
{
    /** @return string|null null: the operator wrote none, and the platform's text goes out */
    public function handoffText(Conversation $conversation, string $language): ?string;
}
