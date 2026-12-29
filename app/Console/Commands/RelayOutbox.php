<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Events\OutboxRelay;
use App\Support\Operations\Heartbeat;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * The outbox relay worker (Doc 01 T-03, FS-02; §12's lag budget).
 *
 * Runs continuously as the dedicated `relay` compose service (advisor ruling,
 * 2026-08-13 — S07 step 14). THE HONEST CORRECTION: this docblock used to claim
 * the command "runs continuously on the outbox-relay Horizon supervisor that
 * Session 0 already provisioned" — that claim was ASPIRATIONAL AND NEVER TRUE.
 * Horizon supervisors run queue jobs, not artisan commands; no process invoked
 * this command anywhere (worker = horizon, scheduler = schedule:work, no compose
 * service), so from Doc 04's landing until the step-14 discovery, zero events
 * were ever relayed in a live stack — C-06 held only inside test processes,
 * which run consumers inline. A command rather than a queued job, deliberately:
 * a job that relays the outbox would itself need to be dispatched onto a queue,
 * and if the queue is the thing that is unavailable, the recovery mechanism is
 * unavailable with it. (That reasoning was always right; the process to run the
 * command is what was missing.)
 *
 * `--once` exists for tests and for a manual drain; without it the command loops with a
 * short sleep between empty passes. The sleep is only on EMPTY passes — after a productive
 * batch it immediately tries again, so a backlog drains at full speed rather than at one
 * batch per tick.
 *
 * PRE-SCHEMA RESILIENCE (S07 step 14, found by the condition-4 CI verdicts):
 * on a fresh stack the relay boots BEFORE migrations exist and its first
 * query died on the missing outbox table (42P01) — locally the compose
 * `unless-stopped` policy papered over the crash loop, but CI's
 * `up --wait` treats a restarting container as a failed bring-up, and
 * EVERY run since the service landed (89c1d8a) failed there: the last
 * green run predates the relay. The loop now treats "the world is not
 * ready" (undefined table 42P01, or a refused/failed connection 08xxx) as
 * an EMPTY PASS — stay alive, sleep, retry — so the process-liveness
 * health stays green while the schema arrives, in CI and on first local
 * boot alike. Every OTHER failure still crashes loudly: a genuinely broken
 * relay must die where FS-01 can see it, and the restart policy remains
 * the second layer, not the first.
 *
 * STOPPING FINISHES THE ROW (ADR 0037). SIGTERM (a deploy) lands between rows, never
 * inside one: the row the relay is on gets its event, its consumers and its mark, then
 * the process ends with 0. A row that was cut in the middle would still be safe — it is
 * done again on the next start — but it would queue its consumers twice for nothing.
 */
final class RelayOutbox extends Command
{
    protected $signature = 'outbox:relay
        {--once : relay a single batch and exit}
        {--batch=100 : rows per pass}
        {--sleep=1 : seconds to wait after an empty pass}';

    protected $description = 'Relay committed outbox rows to the events log and event queues';

    /** Locked out for longer than this: warn, and stop the sign of life. */
    private const LOCKED_OUT_WARN_SECONDS = 30;

    public function handle(OutboxRelay $relay): int
    {
        $batch = (int) $this->option('batch');
        $sleep = (int) $this->option('sleep');
        $once = (bool) $this->option('once');

        $waitingAnnounced = false;
        $lockedOutAnnounced = false;
        $stopping = false;
        $this->trap([SIGTERM, SIGINT], static function () use (&$stopping): void {
            $stopping = true;
        });
        $shouldStop = static function () use (&$stopping): bool {
            return $stopping;
        };

        do {
            if ($stopping) {
                $this->info('outbox:relay: stopped.');

                return self::SUCCESS;
            }

            try {
                $relayed = $relay->relayBatch($batch, $shouldStop);
            } catch (QueryException $e) {
                // The SQLSTATE lives in errorInfo[0]; getCode() is only the
                // SQLSTATE for post-connection errors — a CONNECTION failure
                // reports the pgsql driver int (7) there, which is exactly
                // how the first version of this catch stayed blind in CI
                // (run 31748210036: relay still unhealthy — postgres was not
                // accepting connections yet when the relay booted).
                $sqlstate = $e->errorInfo[0] ?? null;
                $state = is_string($sqlstate) ? $sqlstate : (string) $e->getCode();
                // The full "world is not ready" family, each met in the wild:
                // 42P01 undefined table (pre-migrate — local first boot),
                // 08xxx connection errors (postgres not accepting yet),
                // 57P03 "the database system is starting up" and 3D000
                // "database does not exist" (CI's FRESH initdb window — the
                // states a warm local volume never shows, which is why two
                // fixes shipped blind before this enumeration),
                // 57P01 "terminating connection due to administrator command"
                // (a managed database restarts or resizes) — the same list as
                // lanes:supervise.
                $notReadyYet = in_array($state, ['42P01', '57P01', '57P03', '3D000'], true)
                    || str_starts_with($state, '08');
                if (! $notReadyYet || $once) {
                    throw $e;
                }
                if (! $waitingAnnounced) {
                    $this->warn('outbox schema/connection not ready yet — waiting (42P01/08xxx treated as an empty pass)');
                    $waitingAnnounced = true;
                }
                sleep(max(1, $sleep));

                continue;
            }
            $waitingAnnounced = false;

            // Another session holds the relay's lock. For a moment that is a second relay
            // at work, or a deploy changing over. For longer it means THIS relay does
            // nothing: say so, and give no sign of life, so that ops:doctor shows it.
            $lockedOut = $relay->lockedOutSeconds();
            if ($lockedOut > self::LOCKED_OUT_WARN_SECONDS) {
                if (! $lockedOutAnnounced) {
                    $this->warn(sprintf('outbox:relay: another database session holds the relay lock for %d seconds; this relay does nothing.', (int) $lockedOut));
                    Log::warning('outbox relay is locked out: another database session holds the relay lock', ['seconds' => (int) $lockedOut]);
                    $lockedOutAnnounced = true;
                }
            } else {
                $lockedOutAnnounced = false;

                if (! $once) {
                    Heartbeat::beat(Heartbeat::RELAY);
                }
            }

            if ($relayed > 0) {
                $this->info(sprintf('relayed %d event(s)', $relayed));
            }

            if ($once) {
                return self::SUCCESS;
            }

            if ($relayed === 0) {
                // Only sleep when there was nothing to do — see the class docblock.
                sleep(max(1, $sleep));
            }
        } while (true);
    }
}
