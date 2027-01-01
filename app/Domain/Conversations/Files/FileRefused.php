<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Files;

use RuntimeException;

/** A file that cannot be added to a reply, and why (the page has a sentence for each reason). */
final class FileRefused extends RuntimeException
{
    public const TOO_LARGE = 'too_large';

    public const UNSUPPORTED = 'unsupported';

    public const UNREADABLE = 'unreadable';

    public const INFECTED = 'infected';

    public const NOT_CHECKED = 'not_checked';

    public const TOO_MANY = 'too_many';

    public const REMOVED = 'removed';

    public function __construct(public readonly string $reason)
    {
        parent::__construct('file refused: '.$reason);
    }
}
