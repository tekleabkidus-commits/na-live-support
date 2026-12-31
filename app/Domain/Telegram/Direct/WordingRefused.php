<?php

declare(strict_types=1);

namespace App\Domain\Telegram\Direct;

use DomainException;

/**
 * A menu or a message that may not be saved as it is (Doc 05 FR-27, FR-28). `reason` names the sentence
 * under `telegram.error.*` that the admin reads; `values` fill its placeholders.
 */
final class WordingRefused extends DomainException
{
    /** @param array<string, string|int> $values */
    public function __construct(public readonly string $reason, public readonly string $field, public readonly array $values = [])
    {
        parent::__construct(sprintf('%s refused: %s', $field, $reason));
    }

    /** The page showed something that is no longer there (EC-06's rule, for menus and messages). */
    public static function changedMeanwhile(): self
    {
        return new self('changed_meanwhile', 'seen');
    }

    public function isConflict(): bool
    {
        return $this->reason === 'changed_meanwhile';
    }
}
