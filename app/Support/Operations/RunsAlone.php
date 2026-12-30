<?php

declare(strict_types=1);

namespace App\Support\Operations;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * For a scheduled command that must never run twice at the same time: it reads a row, decides,
 * and writes without looking again, so a second run would repeat or undo the first one.
 *
 * The scheduler's own lock (withoutOverlapping) is the first line, but it is a time: too long, and
 * a killed run blocks the next ones; too short, and a slow run gets a second one beside it. This is
 * the second line: a Postgres session lock, as `lanes:work` and the relay use. It ends with the
 * process that holds it, whatever ended that process, and it also stops a run by hand.
 *
 * The lock is gone when the database session is replaced during the run. A command that goes on after an
 * error (a walk over the tenants) calls stillAlone() before each step: it asks for the lock again, and when
 * another run has it by then, this run ends with a warning and exit code 1.
 *
 * It needs a direct connection; behind a pooler a session lock would mean nothing. That is the
 * connection `pgsql` of `lanes:work`: GuardedPostgresConnector refuses the "-pooler" address of
 * our host (ADR 0024, ADR 0027).
 */
trait RunsAlone
{
    /** Advisory-lock namespace: "swep" in ASCII; the second key is the command's name. */
    private const SWEEP_LOCKS = 0x73776570;

    private ?SessionLock $alone = null;

    /** A command may name a use of it that harms nobody beside another run. */
    protected function mustRunAlone(InputInterface $input): bool
    {
        return true;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (! $this->mustRunAlone($input)) {
            return parent::execute($input, $output);
        }

        $name = (string) $this->getName();
        // Short keepalives: when the machine of this run is lost, the database hears of it
        // after about half a minute, not after hours, and the lock is free (as OutboxRelay).
        $lock = new SessionLock(self::SWEEP_LOCKS, $name, shortKeepalives: true);

        if (! $lock->take()) {
            Log::warning('scheduled command: already running', ['command' => $name, 'metric' => 'scheduler.already_running']);
            $this->info($name.' is already running; this run ends here');

            return self::SUCCESS;
        }

        $this->alone = $lock;

        try {
            return $this->work($input, $output);
        } catch (LockLost) {
            Log::warning('scheduled command: ended, the database session was replaced and another run has the lock now', ['command' => $name, 'metric' => 'scheduler.lock_lost']);
            $this->error($name.': another run has the lock now; this run ends here');

            return self::FAILURE;
        } finally {
            $this->alone = null;
            try {
                if ($lock->taken() && ! $lock->release()) {
                    Log::warning('scheduled command: the lock was not held any more at the end (the database session was replaced during the run)', ['command' => $name, 'metric' => 'scheduler.lock_lost']);
                }
            } catch (QueryException) {
                // The work left its transaction broken; its own error is the one to show.
                // The lock then ends with this process.
            }
        }
    }

    /** Before the next step of a run that goes on after an error. A use that need not run alone goes on as well. */
    protected function stillAlone(): void
    {
        if ($this->alone !== null && ! $this->alone->keep()) {
            throw new LockLost;
        }
    }

    /** The run itself; stillAlone() ends it with LockLost. */
    private function work(InputInterface $input, OutputInterface $output): int
    {
        return parent::execute($input, $output);
    }
}
