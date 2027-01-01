<?php

declare(strict_types=1);

namespace App\Domain\Settings\Transfer;

use RuntimeException;

/** A file or a step that was refused as a whole; `reason` is a key of transfer.refused. */
final class TransferRefused extends RuntimeException
{
    /** @param array<string, string> $facts */
    public function __construct(public readonly string $reason, public readonly array $facts = [])
    {
        parent::__construct($reason);
    }

    public function sentence(): string
    {
        return (string) __('transfer.refused.'.$this->reason, $this->facts);
    }
}
