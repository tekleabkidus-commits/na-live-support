<?php

declare(strict_types=1);

namespace App\Domain\Branding;

use RuntimeException;

/** A change to the look that is not made, with the sentence for it: a key of `branding.refusal` and its values. */
final class BrandingRefused extends RuntimeException
{
    /** @param array<string, string> $values */
    public function __construct(public readonly string $reason, public readonly array $values = [], public readonly int $status = 409)
    {
        parent::__construct($reason);
    }

    public function sentence(): string
    {
        return (string) __('branding.refusal.'.$this->reason, $this->values);
    }
}
