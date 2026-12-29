<?php

declare(strict_types=1);

namespace App\Support\Operations;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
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
 * It needs a direct connection; behind a pooler a session lock would mean nothing. That is the
 * connection `pgsql` of `lanes:work`: GuardedPostgresConnector refuses the "-pooler" address of
 * our host (ADR 0024, ADR 0027).
 */
trait RunsAlone
{
    /** Advisory-lock namespace: "swep" in ASCII; the second key is the command's name. */
    private const SWEEP_LOCKS = 0x73776570;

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
        /** @var object{locked: bool} $row */
        $row = DB::connection('pgsql')->selectOne(
            "SELECT set_config('tcp_keepalives_idle', '10', false), set_config('tcp_keepalives_interval', '5', false),
                    set_config('tcp_keepalives_count', '3', false), pg_try_advisory_lock(?, hashtext(?)) AS locked",
            [self::SWEEP_LOCKS, $name],
        );

        if (! $row->locked) {
            Log::warning('scheduled command: already running', ['command' => $name, 'metric' => 'scheduler.already_running']);
            $this->info($name.' is already running; this run ends here');

            return self::SUCCESS;
        }

        try {
            return parent::execute($input, $output);
        } finally {
            try {
                /** @var object{unlocked: bool} $unlock */
                $unlock = DB::connection('pgsql')->selectOne('SELECT pg_advisory_unlock(?, hashtext(?)) AS unlocked', [self::SWEEP_LOCKS, $name]);

                if (! $unlock->unlocked) {
                    Log::warning('scheduled command: the lock was not held any more at the end (the database session was replaced during the run)', ['command' => $name, 'metric' => 'scheduler.lock_lost']);
                }
            } catch (QueryException) {
                // The work left its transaction broken; its own error is the one to show.
                // The lock then ends with this process.
            }
        }
    }
}
