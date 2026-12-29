<?php

declare(strict_types=1);

namespace App\Support\Operations;

use Throwable;

/**
 * One word for an outside uptime checker: is the platform moving now? (Doc 18 FR-04/FR-19.)
 * A single lost message is told by email (MessageChecks) and never turns this word (owner ruling).
 *
 * It is public, so it says nothing else, and asking often must cost nothing: each web worker
 * keeps its last answer for a moment. In the worker's own memory, not in a cache — the caches
 * are among the things that can be broken.
 */
final class PlatformHealth
{
    private const KEEP_SECONDS = 15;

    /** @var array{0: float, 1: bool}|null monotonic seconds, answer */
    private static ?array $last = null;

    public function __construct(private readonly ProcessChecks $processes, private readonly Uptime $uptime) {}

    public function ok(): bool
    {
        if ($this->uptime->justStarted()) {
            return true;
        }

        if (self::$last === null || self::now() - self::$last[0] >= self::KEEP_SECONDS) {
            $ok = $this->examine();
            self::$last = [self::now(), $ok]; // after the look: a slow one must not be repeated at once
        }

        return self::$last[1];
    }

    private static function now(): float
    {
        return hrtime(true) / 1e9;
    }

    /** For tests: forget the last answer. */
    public static function reset(): void
    {
        self::$last = null;
    }

    private function examine(): bool
    {
        foreach ($this->processes->moving() as $check) {
            try {
                ($check->probe)();
            } catch (Finding $finding) {
                if ($finding->isProblem) {
                    return false;
                }
            } catch (Throwable) {
                return false;
            }
        }

        return true;
    }
}
