<?php

declare(strict_types=1);

namespace App\Domain\Settings;

use RuntimeException;
use Throwable;

/** A change that was not made; `reason` is a key of settings.pending. */
final class ChangeRefused extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly string $detail = '', ?Throwable $previous = null)
    {
        parent::__construct($detail === '' ? $reason : $detail, previous: $previous);
    }

    public function sentence(): string
    {
        return (string) __('settings.pending.'.$this->reason, ['reason' => $this->detail]);
    }
}
