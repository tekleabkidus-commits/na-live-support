<?php

declare(strict_types=1);

namespace App\Support\Operations;

/**
 * How long this machine (container) runs. Right after a deploy the workers, the relay and the
 * lanes have not given their first sign of life, so for a moment everything looks stopped.
 *
 * It is the age of process 1, not of this PHP process: Octane replaces its workers all the time
 * and the scheduler starts a new process every minute, and neither is a start of the platform.
 * Both numbers come from the kernel, not from a clock (C-11).
 */
class Uptime
{
    public const GRACE_SECONDS = 120;

    /** The kernel counts process start times in 1/100 s on every Linux that PHP runs on. */
    private const TICKS_PER_SECOND = 100;

    /** Where the kernel does not tell, there is no grace: a false alarm is better than silence. */
    public function justStarted(): bool
    {
        $seconds = $this->seconds();

        return $seconds !== null && $seconds < self::GRACE_SECONDS;
    }

    public function seconds(): ?float
    {
        $stat = @file_get_contents('/proc/1/stat');
        $uptime = @file_get_contents('/proc/uptime');

        return is_string($stat) && is_string($uptime) ? self::age($stat, $uptime) : null;
    }

    public static function age(string $stat, string $uptime): ?float
    {
        // The process name stands in brackets and may itself hold spaces and brackets.
        $fields = explode(' ', trim(substr($stat, (int) strrpos($stat, ')') + 1)));
        $startedAt = $fields[19] ?? null;
        $now = strtok($uptime, ' ');

        if (! is_numeric($startedAt) || ! is_numeric($now)) {
            return null;
        }
        $age = (float) $now - (float) $startedAt / self::TICKS_PER_SECOND;

        return $age < 0 ? null : $age; // below zero the two numbers do not belong to one clock
    }
}
