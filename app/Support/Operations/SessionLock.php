<?php

declare(strict_types=1);

namespace App\Support\Operations;

use Illuminate\Support\Facades\DB;

/**
 * A Postgres session lock of a long run on the connection `pgsql`: it ends with the database
 * session that took it, whatever ended that session.
 *
 * That also means: when the framework replaces a lost session, the run goes on WITHOUT its lock.
 * So this class remembers the session (its backend pid) that has the lock, and keep() asks for
 * the lock again in a new one. It never asks again in the same session: Postgres counts a session
 * lock, and one unlock at the end would then not be enough.
 */
final class SessionLock
{
    /** The backend pid of the session that has the lock; null = we do not have it. */
    private ?int $session = null;

    /** @param bool $shortKeepalives a lost machine is noticed after about half a minute, not after hours; the last of the four
     *                              limits is for an answer that is on its way to it, when no keep-alive question is sent (ADR 0052) */
    public function __construct(
        private readonly int $namespace,
        private readonly string $name,
        private readonly bool $shortKeepalives = false,
    ) {}

    /** Ask for the lock; false when another session has it. */
    public function take(): bool
    {
        $keepalives = $this->shortKeepalives
            ? "set_config('tcp_keepalives_idle', '10', false), set_config('tcp_keepalives_interval', '5', false), set_config('tcp_keepalives_count', '3', false), set_config('tcp_user_timeout', '25000', false), "
            : '';
        /** @var object{session: int, locked: bool} $row */
        $row = DB::connection('pgsql')->selectOne(
            "SELECT {$keepalives}pg_backend_pid() AS session, pg_try_advisory_lock(?, hashtext(?)) AS locked",
            [$this->namespace, $this->name],
        );
        $this->session = $row->locked ? $row->session : null;

        return $row->locked;
    }

    /** Still ours? In a replaced session it is asked for again; false when another one has it by now. */
    public function keep(): bool
    {
        if ($this->session === null) {
            return false;
        }

        return DB::connection('pgsql')->scalar('SELECT pg_backend_pid()') === $this->session || $this->take();
    }

    /** Do we have it, as far as we know? */
    public function taken(): bool
    {
        return $this->session !== null;
    }

    /** Give it back; false when it was not ours any more (the session was replaced after the last keep()). */
    public function release(): bool
    {
        $this->session = null;
        /** @var object{unlocked: bool} $row */
        $row = DB::connection('pgsql')->selectOne('SELECT pg_advisory_unlock(?, hashtext(?)) AS unlocked', [$this->namespace, $this->name]);

        return $row->unlocked;
    }
}
