<?php

declare(strict_types=1);

namespace App\Support\Realtime;

use RuntimeException;

/** The last attempt to cut someone's live connection failed (Doc 07 SEC-01). Lands in failed_jobs. */
final class LiveConnectionNotClosed extends RuntimeException
{
    /** @param list<string> $userIds */
    public static function after(int $attempts, array $userIds): self
    {
        return new self(sprintf('live connections still open after %d attempts for user(s): %s', $attempts, implode(', ', $userIds)));
    }
}
