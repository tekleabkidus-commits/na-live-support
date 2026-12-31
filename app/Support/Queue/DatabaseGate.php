<?php

declare(strict_types=1);

namespace App\Support\Queue;

use App\Support\Database\DatabaseAway;
use App\Support\Tenancy\RlsSession;
use Illuminate\Database\Connection;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDO;
use Throwable;

/**
 * No queue worker takes a job while the database is away (ADR 0054). The jobs wait in their line, in their order,
 * and use up no try. One object per process; the worker asks it before each pop (Looping).
 *
 * WHAT IT COSTS WHEN ALL IS WELL: one `SELECT 1` in ASK_AGAIN_SECONDS for each process, on the session the process
 * has anyway. A process without a session asks once, at its start, and closes what it opened.
 */
final class DatabaseGate
{
    /** A good answer counts this long. */
    public const ASK_AGAIN_SECONDS = 5.0;

    /** The last good answer, on a clock that only goes forward; null = in doubt. */
    private ?float $goodAt = null;

    private bool $closed = false;

    /** Nobody has asked yet: this process has just started. */
    private bool $fresh = true;

    /** @return false|null false: take no job now */
    public function looping(Looping $event): ?bool
    {
        return $this->open() ? null : false;
    }

    public function jobFailed(JobExceptionOccurred $event): void
    {
        if ($event->job instanceof ReturnableJob && DatabaseAway::isBehind($event->exception)) {
            $this->doubt();
        }
    }

    /** A job met a database that is away: ask before the next one is taken, on a new session. */
    public function doubt(): void
    {
        $this->goodAt = null;
        app(RlsSession::class)->giveUp($this->connection());
    }

    public function open(): bool
    {
        $connection = $this->connection();
        $hadSession = $connection->getRawPdo() instanceof PDO;

        if ($this->goodAt !== null && (! $hadSession || self::now() - $this->goodAt < self::ASK_AGAIN_SECONDS)) {
            return true;
        }

        try {
            $connection->select('SELECT 1');
        } catch (Throwable $e) {
            if (! DatabaseAway::isBehind($e)) {
                // Not "away": a wrong setting, for example. The job then says what is wrong, as before.
                report($e);

                return true;
            }

            $this->close();

            return false;
        }

        if ($this->fresh && ! $hadSession) {
            $connection->disconnect();
        }
        $this->fresh = false;
        $this->goodAt = self::now();
        $this->say(closed: false);

        return true;
    }

    public function close(): void
    {
        $this->goodAt = null;
        $this->fresh = false;
        $this->say(closed: true);
    }

    private function say(bool $closed): void
    {
        if ($this->closed === $closed) {
            return;
        }

        $this->closed = $closed;
        $closed
            ? Log::warning('the database is away: this queue worker takes no job until it answers', ['metric' => 'queue.database_away'])
            : Log::info('the database answers again: this queue worker goes on', ['metric' => 'queue.database_back']);
    }

    private function connection(): Connection
    {
        return DB::connection();
    }

    private static function now(): float
    {
        return hrtime(true) / 1e9;
    }
}
