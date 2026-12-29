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

    /** A little more than the hour of the emails, so that both do not end in the wrong order. */
    private const TOLD_SECONDS = self::HOUR + 120;

    /** How long nobody sends again what a mail server took without saying so. */
    private const MAYBE_SECONDS = 900;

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
     * closed since. It counts again only after it took over what the other one knows.
     */
    private function bringUpToDate(): void
    {
        $this->inEachStore(fn (string $store): mixed => $this->command($store, 'setex', ['probe', 60, '1']));
        if ($this->away !== []) {
            return;
        }
        foreach ([['durable', 'volatile'], ['volatile', 'durable']] as [$old, $good]) {
            $now = [];
            $this->inEachStore(function (string $store) use ($old, $good, &$now): void {
                if ($store === $good && is_string($this->command($good, 'get', ["stale:{$old}"]))) {
                    $now = ['open' => (array) $this->command($good, 'hgetall', ['open']), 'held' => (array) $this->command($good, 'hgetall', ['held'])];
                }
            });
            $this->inEachStore(function (string $store) use ($old, $now): void {
                foreach ($store === $old ? $now : [] as $key => $names) {
                    $this->command($old, 'del', [$key]);
                    foreach ($names as $name => $mark) {
                        $this->command($old, 'hset', [$key, $name, is_numeric($mark) ? (int) $mark : 0]);
                    }
                    $this->command($old, 'expire', [$key, self::KEEP_SECONDS]);
                }
            });
            if ($now !== [] && $this->away === []) {
                $this->inEachStore(fn (string $store): mixed => $store === $good ? $this->command($good, 'del', ["stale:{$old}"]) : null);
            }
        }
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
        return $this->marked('told', $names);
    }

    /** @param list<string> $names what was in an email that the mail server took without saying so */
    public function maybeTold(array $names): void
    {
        $this->inEachStore(function (string $store) use ($names): void {
            foreach ($names as $name) {
                $this->command($store, 'setex', ["maybe:{$name}", self::MAYBE_SECONDS, '1']);
            }
        });
    }

    /**
     * @param  list<string>  $names
     * @return list<string> those that wait before they are sent again
     */
    public function waiting(array $names): array
    {
        return $this->marked('maybe', $names);
    }

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    private function marked(string $as, array $names): array
    {
        $found = [];
        $this->inEachStore(function (string $store) use ($as, $names, &$found): void {
            foreach ($names as $name) {
                if (in_array($this->command($store, 'exists', ["{$as}:{$name}"]), [1, true], true)) {
                    $found[] = $name;
                }
            }
        });

        return array_values(array_unique($found));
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
        $stopped = null;
        $this->inEachStore(function (string $store) use (&$stopped): void {
            $name = $this->command($store, 'get', ['looking']);
            $stopped = is_string($name) && $name !== '' ? $name : $stopped;
            $this->command($store, 'del', ['looking']);
        });

        return $stopped;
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
