<?php

declare(strict_types=1);

namespace App\Support\Operations;

use Closure;
use Illuminate\Support\Facades\Redis;
use RuntimeException;
use Throwable;

/**
 * What somebody has been told, so that nobody is told every minute.
 *
 * Kept in both caches. The live queue cache does not keep its data over a restart, the fast
 * cache may throw entries away, and either can be the very thing that is broken. A problem is
 * forgotten only when both have lost it. Then it is told once more, and no "solved" can be sent
 * for something nobody was told about: forgetting is always on the safe side.
 */
final class OpenProblems
{
    private const KEY = 'platform:alerts:';

    private const STORES = ['durable', 'volatile'];

    private const KEEP_SECONDS = 30 * 86400;

    private const HOUR = 3600;

    /** A test alert that no scheduled run has taken by then is gone. */
    public const TEST_SECONDS = 600;

    /** A little more than the hour of the emails, so that both do not end in the wrong order. */
    private const TOLD_SECONDS = self::HOUR + 120;

    /**
     * Longer than Limits::orKill and the minute until the next run; shorter than the lock of the
     * scheduler, so that a run killed with its container is not blamed on the service.
     */
    private const LOOKING_SECONDS = 240;

    /** @var list<string> stores that failed in this run: asking again only costs time */
    private array $away = [];

    /** @return array<string, int> name of the check => the newest thing it was told about (Finding::$mark) */
    public function all(): array
    {
        $this->bringUpToDate();
        $known = [];
        $this->inEachStore(function (string $store) use (&$known): void {
            foreach ((array) $this->command($store, 'hgetall', ['open']) as $name => $mark) {
                $known[(string) $name] = max($known[$name] ?? 0, is_numeric($mark) ? (int) $mark : 0);
            }
        });

        return $known;
    }

    /**
     * A store that was away, or that can be read but not written, still holds what has been
     * closed since: it takes over what the other one knows. A store that restarted empty gets
     * back what it lost, so that the other one may be the next to fail.
     */
    private function bringUpToDate(): void
    {
        $this->inEachStore(fn (string $store): mixed => $this->command($store, 'setex', ['probe', 60, '1']));
        $has = $stale = [];
        $this->inEachStore(function (string $store) use (&$has, &$stale): void {
            foreach (['open', 'held'] as $key) {
                $has[$key][$store] = array_map(static fn (mixed $mark): int => is_numeric($mark) ? (int) $mark : 0, (array) $this->command($store, 'hgetall', [$key]));
            }
            $stale = [...$stale, ...$this->staleSays($store)];
        });
        if ($this->away !== []) {
            return;
        }
        if (count(array_unique($stale)) === 1) { // its note for a test alert is old news, too
            foreach (['test', 'test:last'] as $key) {
                $this->command($stale[0], 'del', [$key]);
            }
        }
        foreach ($has as $key => $stores) {
            $true = [];
            foreach (array_diff_key($stores, array_flip($stale)) ?: $stores as $names) {
                foreach ($names as $name => $mark) {
                    $true[$name] = max($true[$name] ?? 0, $mark);
                }
            }
            $this->inEachStore(function (string $store) use ($key, $stores, $true): void {
                if (array_diff_assoc($true, $stores[$store]) !== [] || array_diff_key($stores[$store], $true) !== []) {
                    $this->command($store, 'del', [$key]);
                    foreach ($true as $name => $mark) {
                        $this->command($store, 'hset', [$key, $name, $mark]);
                    }
                    $this->command($store, 'expire', [$key, self::KEEP_SECONDS]);
                }
            });
        }
        if ($stale !== [] && $this->away === []) {
            $this->inEachStore(function (string $store): void {
                foreach (self::STORES as $other) {
                    $this->command($store, 'del', ["stale:{$other}"]);
                }
            });
        }
    }

    /** @return list<string> the stores that failed while this one worked, and did not catch up yet */
    private function staleSays(string $store): array
    {
        return array_values(array_filter(self::STORES, fn (string $other): bool => is_string($this->command($store, 'get', ["stale:{$other}"]))));
    }

    /** @param array<string, int> $marks name of the check => mark */
    public function open(array $marks): void
    {
        $this->inEachStore(function (string $store) use ($marks): void {
            foreach ($marks as $name => $mark) {
                $this->command($store, 'hset', ['open', $name, (string) $mark]);
            }
            $this->command($store, 'expire', ['open', self::KEEP_SECONDS]);
        });
    }

    /** @param list<string> $names */
    public function close(array $names): void
    {
        $this->remove('open', $names);
    }

    /** Emails since the first one of this hour. */
    public function emails(): int
    {
        $sent = 0;
        $this->inEachStore(function (string $store) use (&$sent): void {
            $count = $this->command($store, 'get', ['emails']);
            $sent = max($sent, is_numeric($count) ? (int) $count : 0);
        });

        return $sent;
    }

    /** @param list<string> $names what the email was about */
    public function emailSent(array $names): void
    {
        $this->inEachStore(function (string $store) use ($names): void {
            if ($this->command($store, 'incr', ['emails']) === 1) {
                $this->command($store, 'expire', ['emails', self::HOUR]);
            }
            foreach ($names as $name) {
                $this->command($store, 'setex', ["told:{$name}", self::TOLD_SECONDS, '1']);
            }
        });
    }

    /** From now on, for an hour: only what was in no email of the last hour. */
    public function startQuietHour(int $emails): void
    {
        $this->inEachStore(fn (string $store): mixed => $this->command($store, 'setex', ['emails', self::HOUR, (string) $emails]));
    }

    /**
     * @param  list<string>  $names
     * @return list<string> those that were in an email of the last hour
     */
    public function toldLately(array $names): array
    {
        $told = [];
        $this->inEachStore(function (string $store) use ($names, &$told): void {
            foreach ($names as $name) {
                if (in_array($this->command($store, 'exists', ["told:{$name}"]), [1, true], true)) {
                    $told[] = $name;
                }
            }
        });

        return array_values(array_unique($told));
    }

    /** @return list<string> what changed and was held back */
    public function held(): array
    {
        $names = [];
        $this->inEachStore(function (string $store) use (&$names): void {
            $names = [...$names, ...array_keys((array) $this->command($store, 'hgetall', ['held']))];
        });

        return array_values(array_unique(array_map(strval(...), $names)));
    }

    /** @param list<string> $names */
    public function hold(array $names): void
    {
        $this->inEachStore(function (string $store) use ($names): void {
            foreach ($names as $name) {
                $this->command($store, 'hset', ['held', $name, '1']);
            }
            $this->command($store, 'expire', ['held', self::KEEP_SECONDS]);
        });
    }

    /** @param list<string> $names */
    public function release(array $names): void
    {
        $this->remove('held', $names);
    }

    /** Written before a look that could be the last thing this process does (Limits::orKill). */
    public function lookingAt(string $name): void
    {
        $this->inEachStore(fn (string $store): mixed => $this->command($store, 'setex', ['looking', self::LOOKING_SECONDS, $name]));
    }

    /** What the last run was looking at when it was stopped; asking forgets it. */
    public function stoppedAt(): ?string
    {
        $names = $stale = [];
        $this->inEachStore(function (string $store) use (&$names, &$stale): void {
            $name = $this->command($store, 'get', ['looking']);
            $this->command($store, 'del', ['looking']); // a store that cannot forget it is not believed
            $names[$store] = $name;
            $stale = [...$stale, ...$this->staleSays($store)];
        });
        $names = array_filter(array_diff_key($names, array_flip($stale)), static fn (mixed $name): bool => is_string($name) && $name !== '');

        return array_values($names)[0] ?? null;
    }

    /**
     * Leaves a note for the next scheduled run: send one test email. Not when one waits already.
     *
     * @return string|null "waiting"; or how the last one of this day ended: "asked" (no run took it),
     *                     "taken" (not confirmed by the mail server), "sent"; null when there was none
     */
    public function askForTest(): ?string
    {
        $says = $stale = [];
        $this->inEachStore(function (string $store) use (&$says, &$stale): void {
            $says[$store] = $this->command($store, 'get', ['test']) === '1' ? 'waiting' : $this->command($store, 'get', ['test:last']);
            $stale = [...$stale, ...$this->staleSays($store)];
        });
        $says = array_filter(array_diff_key($says, array_flip($stale)), is_string(...));
        if (in_array('waiting', $says, true)) {
            return 'waiting';
        }
        $this->inEachStore(fn (string $store): mixed => $this->command($store, 'setex', ['test', self::TEST_SECONDS, '1']));
        $this->testIs('asked');

        return array_values($says)[0] ?? null;
    }

    /** Is a test email wanted? Asking takes the note away: one note, one try. */
    public function takeTest(): bool
    {
        $wanted = false;
        $this->inEachStore(function (string $store) use (&$wanted): void {
            // A store that cannot forget it is not believed, or a test would come every minute.
            $wanted = $this->command($store, 'del', ['test']) === 1 || $wanted;
        });
        if ($wanted) {
            $this->testIs('taken');
        }

        return $wanted;
    }

    public function testSent(): void
    {
        $this->testIs('sent');
    }

    private function testIs(string $state): void
    {
        $this->inEachStore(fn (string $store): mixed => $this->command($store, 'setex', ['test:last', 86400, $state]));
    }

    /** @param list<string> $names */
    private function remove(string $key, array $names): void
    {
        $this->inEachStore(function (string $store) use ($key, $names): void {
            foreach ($names as $name) {
                $this->command($store, 'hdel', [$key, $name]);
            }
        });
    }

    /** @param non-empty-list<int|string> $arguments the first one is the key, without our prefix */
    private function command(string $store, string $command, array $arguments): mixed
    {
        $arguments[0] = self::KEY.$arguments[0];

        return Redis::connection($store)->command($command, $arguments);
    }

    /**
     * One store is enough. With neither, the memory is gone and the caller must not guess.
     *
     * @param  Closure(string): mixed  $work
     */
    private function inEachStore(Closure $work): void
    {
        $before = $this->away;
        foreach (array_diff(self::STORES, $this->away) as $store) {
            try {
                $work($store);
            } catch (Throwable) {
                $this->away[] = $store;
            }
        }
        if (count($this->away) === count(self::STORES)) {
            throw new RuntimeException('both caches are away');
        }
        foreach (array_diff($this->away, $before) as $gone) {
            $this->inEachStore(fn (string $store): mixed => $this->command($store, 'setex', ["stale:{$gone}", self::KEEP_SECONDS, '1']));
        }
    }
}
