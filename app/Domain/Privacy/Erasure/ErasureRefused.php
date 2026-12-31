<?php

declare(strict_types=1);

namespace App\Domain\Privacy\Erasure;

use DomainException;

/** A step that the rules of an erasure do not allow now. The code names it (`privacy.error.*`). */
final class ErasureRefused extends DomainException
{
    /** @param array<string, mixed> $values */
    private function __construct(public readonly string $reason, public readonly array $values)
    {
        parent::__construct("erasure refused: {$reason}");
    }

    /** @param array<string, mixed> $values */
    public static function because(string $reason, array $values = []): self
    {
        return new self($reason, $values);
    }
}
