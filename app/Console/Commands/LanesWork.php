<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Concerns\ResolvesTenantOption;
use App\Console\Concerns\StopsWhenAsked;
use App\Domain\Conversations\Outbound\FileSendProcesses;
use App\Domain\Conversations\Outbound\LaneRepair;
use App\Domain\Conversations\Outbound\LaneWorker;
use App\Domain\Conversations\Outbound\SendingReconciler;
use App\Support\Operations\LockLost;
use App\Support\Operations\SessionLock;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * FR-15/T-02's lane worker process (ADR 0008's infra note: a worker-container
 * process per ADR 0007's precedent, NOT a Horizon queue family — lanes are Redis
 * lists consumed round-robin, and Horizon's per-job model cannot express "one
 * attempt per lane per cycle").
 *
 * Tenant-scoped by T-05's console rule: one tenant per process, --tenant
 * mandatory, deliberately no all-tenants mode — `lanes:supervise` (the `lanes`
 * compose service, ADR 0024) runs one `lanes:work --tenant=<id>` per active
 * tenant. Cross-tenant lane work would need PlatformConnection and would put
 * every tenant's ordering in one blast radius.
 *
 * ONE WORKER PER TENANT IS PHYSICS, NOT A HABIT. Two workers on one tenant would
 * both read the same lane head and both send it — the customer gets the message
 * twice. So a worker holds a Postgres session lock for its tenant and a second one
 * refuses to start. The lock dies with the connection, so a killed worker never
 * leaves it behind. A worker whose connection was lost and replaced has lost it too: it
 * asks for it again before the next lane, and when another worker has it by then, it ends
 * (exit code 1; `lanes:supervise` starts a new one).
 *
 * STOPPING FINISHES THE CYCLE. SIGTERM (a deploy, a paused tenant) lands between
 * sends, never inside one: a worker killed mid-send leaves its row in `sending`,
 * and that holds the conversation's lane.
 *
 * A REPLY WITH A FILE GOES OUT BESIDE THE LOOP (FileSendProcesses): an upload can take most of a minute, and the other
 * customers must not wait for it. This worker ends only when its uploads have ended.
 *
 * AFTER A CRASH, IT CLEANS UP FIRST. At start and every few seconds it runs
 * SendingReconciler (SS-04, ADR 0025) between sends: a message a dead worker left in
 * `sending` is decided, and its conversation moves again.
 *
 * `--once` runs a single cycle and exits — the test/drill mode, and the honest
 * building block: the loop is just cycles.
 */
final class LanesWork extends Command
{
    use ResolvesTenantOption;
    use StopsWhenAsked;

    /** Idle pause between cycles; short enough that NFR-02's 2 s p95 holds. */
    private const CYCLE_SLEEP_MICROSECONDS = 200_000;

    /** How often a row left in `sending` is looked for; each look is one small query. */
    private const RECONCILE_EVERY_SECONDS = 10;

    /** How often a reply that is in no lane is looked for (LaneRepair); one small query. */
    private const REPAIR_EVERY_SECONDS = 60;

    /** Advisory-lock namespace: "lane" in ASCII; the second key is the tenant. */
    private const LOCK_NAMESPACE = 0x6C616E65;

    protected $signature = 'lanes:work {--tenant= : The tenant whose lanes to consume} {--once : Run one cycle and exit}';

    protected $description = 'Consume per-conversation outbound FIFO lanes for one tenant (Doc 04 FR-15, T-02)';

    public function handle(LaneWorker $worker, SendingReconciler $reconciler, LaneRepair $repair): int
    {
        $this->bindTenantFromOption();
        $this->listenForStop();

        $tenantId = (string) $this->option('tenant');

        // Short keep-alives: when the line to this worker dies, the next one has the lock after about half a minute.
        $lock = new SessionLock(self::LOCK_NAMESPACE, $tenantId, shortKeepalives: true);

        if (! $lock->take()) {
            $this->error(sprintf('lanes:work: another worker already serves tenant %s — refusing to send twice.', $tenantId));

            return self::FAILURE;
        }

        $goOn = function () use ($lock): bool {
            if (! $lock->keep()) {
                throw new LockLost;
            }

            return ! $this->stopAsked();
        };
        $files = new FileSendProcesses($tenantId, fn (string $words) => $this->output->write($words));
        $reconcileAt = 0;
        $repairAt = 0;

        try {
            do {
                if (hrtime(true) >= min($reconcileAt, $repairAt)) {
                    $goOn();
                }

                if (hrtime(true) >= $reconcileAt) {
                    $reconciler->reconcile(CarbonImmutable::now('UTC'));
                    $reconcileAt = hrtime(true) + self::RECONCILE_EVERY_SECONDS * 1_000_000_000;
                }

                // After the reconciler: a row it just moved out of `sending` is not old
                // enough for the repair, so the two never act on one row in one pass.
                if (hrtime(true) >= $repairAt) {
                    $repair->repair(CarbonImmutable::now('UTC'));
                    $repairAt = hrtime(true) + self::REPAIR_EVERY_SECONDS * 1_000_000_000;
                }

                $attempts = $worker->processOnce(CarbonImmutable::now('UTC'), $goOn, static fn (): CarbonImmutable => CarbonImmutable::now('UTC'), $files);

                if (! $this->option('once') && $attempts === 0) {
                    usleep(self::CYCLE_SLEEP_MICROSECONDS);
                }
            } while (! $this->option('once') && ! $this->stopAsked());
        } catch (LockLost) {
            Log::warning('lanes:work: ended, the database session was replaced and another worker has the lock now', ['tenant_id' => $tenantId, 'metric' => 'messaging.lanes.lock_lost']);
            $this->error(sprintf('lanes:work: the database session was replaced and the lock is held by another worker now — tenant %s, this worker ends.', $tenantId));

            return self::FAILURE;
        } finally {
            $files->finish();
            if ($lock->taken()) {
                $lock->release();
            }
        }

        $this->info(sprintf('lanes:work: cycle complete (%d send attempt(s)).', $attempts));

        return self::SUCCESS;
    }
}
