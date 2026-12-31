<?php

declare(strict_types=1);

namespace App\Support\Queue;

use App\Support\Database\DatabaseAway;
use App\Support\Tenancy\RlsSession;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * No queue worker takes a job while the database is away (ADR 0054). The jobs wait in their line, in their order,
 * and use up no try. One object per process; the worker asks it before each pop (Looping).
 *
 * WHAT IT COSTS WHEN ALL IS WELL: one `SELECT 1` in ASK_AGAIN_SECONDS for each process, always on the same session, the one its
 * jobs use too.
 */
final class DatabaseGate
{
    /** A good answer counts this long. */
    public const ASK_AGAIN_SECONDS = 5.0;

    /** The last good answer, on a clock that only goes forward; null = in doubt. */
    private ?float $goodAt = null;

    private bool $closed = false;

    /** A job, or this gate, met a database that is away; nobody has had a good answer since. */
    private bool $doubt = false;

    /** @return false|null false: take no job now */
    public function looping(Looping $event): ?bool
    {
        return $this->open() ? null : false;
    }

    /** JobAttempted is the event that also comes when the failure of a job could not be written down. */
    public function jobAttempted(JobAttempted $event): void
    {
        if ($event->exception !== null && $event->job instanceof ReturnableJob && DatabaseAway::isBehind($event->exception)) {
            $this->doubt();
        }
    }

    /** A job met a database that is away: ask before the next one is taken, on a new session. */
    public function doubt(): void
    {
        $this->goodAt = null;
        $this->doubt = true;
        app(RlsSession::class)->giveUp($this->connection());
    }

    /**
     * A job that could not clear up leaves its company bound, so that the record of its failure can name it (C-14). The
     * session that is opened next must not get that company (N-01): here it is left behind, before anybody asks.
     */
    public function leaveTheLastCompany(): void
    {
        if (! $this->doubt) {
            return;
        }

        app(TenantContext::class)->clear();
        $rls = app(RlsSession::class);
        if ($rls->mayName($this->connection())) {
            $rls->giveUp($this->connection());
        }
    }

    public function open(): bool
    {
        if ($this->goodAt !== null && self::now() - $this->goodAt < self::ASK_AGAIN_SECONDS) {
            return true;
        }

        $this->leaveTheLastCompany();

        try {
            $this->connection()->select('SELECT 1');
        } catch (Throwable $e) {
            if (! DatabaseAway::isBehind($e)) {
                // Not "away": a wrong setting, for example. The job then says what is wrong, as before.
                report($e);

                return true;
            }

            $this->close();

            return false;
        }

        $this->doubt = false;
        $this->goodAt = self::now();
        $this->say(closed: false);

        return true;
    }

    public function close(): void
    {
        $this->goodAt = null;
        $this->doubt = true;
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
