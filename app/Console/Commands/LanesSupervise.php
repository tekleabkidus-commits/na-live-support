<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Foundation\Tenancy\TenantState;
use App\Support\Operations\Heartbeat;
use App\Support\Tenancy\PlatformActor;
use App\Support\Tenancy\PlatformConnection;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

use function Illuminate\Support\artisan_binary;
use function Illuminate\Support\php_binary;

/**
 * The `lanes` service (ADR 0024): one `lanes:work --tenant=<id>` child process per
 * ACTIVE tenant (Doc 01 T-05), reconciled against the tenant list for ever.
 *
 *   a tenant becomes active  → a worker starts within --interval seconds
 *   a tenant stops being one → its worker finishes its cycle and stops (only
 *                              `active` allows outbound sends)
 *   a worker dies            → it is started again, at most once per
 *                              RESTART_BACKOFF_SECONDS, and nobody else's stops
 *   SIGTERM                  → every worker finishes its cycle, then this exits
 *
 * THIS PROCESS NEVER TOUCHES A LANE. It reads tenant ids over PlatformConnection
 * (the app role cannot list tenants — that is the point of RLS) and nothing else;
 * each child binds its one tenant exactly as an operator's shell would. A crash in
 * one tenant's worker therefore stays that tenant's problem.
 *
 * BEFORE THE SCHEMA EXISTS, or while Postgres is away, the tenant list is UNKNOWN,
 * which is not the same as EMPTY: running workers are left alone and the read is
 * tried again (the outbox:relay reasoning, same SQLSTATE family).
 */
final class LanesSupervise extends Command
{
    private const RESTART_BACKOFF_SECONDS = 5;

    /** Inside the service's stop_grace_period, so Docker never has to SIGKILL. */
    private const STOP_TIMEOUT_SECONDS = 30;

    private const TICK_MICROSECONDS = 500_000;

    protected $signature = 'lanes:supervise {--interval=10 : seconds between reads of the active-tenant list}';

    protected $description = 'Run one lanes:work process per active tenant (Doc 04 FR-15, Doc 01 T-05)';

    /** @var array<string, Process> tenant id → its worker */
    private array $workers = [];

    /** @var array<string, float> tenant id → monotonic seconds of the last start */
    private array $startedAt = [];

    private bool $stopping = false;

    private bool $waitingAnnounced = false;

    public function handle(): int
    {
        $this->trap([SIGTERM, SIGINT], function (): void {
            $this->stopping = true;
        });

        $interval = max(1, (int) $this->option('interval'));
        $tenantIds = [];
        $readAt = null;

        while (! $this->stopping) {
            if ($readAt === null || $this->monotonicSeconds() - $readAt >= $interval) {
                $tenantIds = $this->activeTenantIds() ?? $tenantIds;
                $readAt = $this->monotonicSeconds();
            }

            $this->reconcile($tenantIds);
            Heartbeat::beat(Heartbeat::LANES);
            usleep(self::TICK_MICROSECONDS);
        }

        $this->stop(array_keys($this->workers));
        $this->info('lanes:supervise: stopped.');

        return self::SUCCESS;
    }

    /** @param list<string> $tenantIds */
    private function reconcile(array $tenantIds): void
    {
        $this->stop(array_values(array_diff(array_keys($this->workers), $tenantIds)));

        foreach ($tenantIds as $tenantId) {
            $worker = $this->workers[$tenantId] ?? null;

            // isRunning() also forwards whatever the child has written since.
            if ($worker !== null && $worker->isRunning()) {
                continue;
            }

            if ($worker !== null) {
                $this->warn(sprintf('lanes:supervise: worker for tenant %s exited (%s) — restarting.', $tenantId, $worker->getExitCode() ?? 'signal'));
                unset($this->workers[$tenantId]);
            }

            if ($this->monotonicSeconds() - ($this->startedAt[$tenantId] ?? -INF) >= self::RESTART_BACKOFF_SECONDS) {
                $this->start($tenantId);
            }
        }
    }

    private function start(string $tenantId): void
    {
        $worker = new Process([php_binary(), artisan_binary(), 'lanes:work', '--tenant='.$tenantId], base_path(), timeout: null);
        // The child's words belong in this container's log; nothing is buffered here.
        $worker->disableOutput();
        $worker->start(function (string $type, string $buffer): void {
            $this->output->write($buffer);
        });

        $this->workers[$tenantId] = $worker;
        $this->startedAt[$tenantId] = $this->monotonicSeconds();
        $this->info(sprintf('lanes:supervise: worker started for tenant %s.', $tenantId));
    }

    /**
     * Ask all of them first, then wait: the slowest worker sets the time, not the sum.
     *
     * @param  list<string>  $tenantIds
     */
    private function stop(array $tenantIds): void
    {
        foreach ($tenantIds as $tenantId) {
            if ($this->workers[$tenantId]->isRunning()) {
                $this->workers[$tenantId]->signal(SIGTERM);
            }
        }

        $deadline = $this->monotonicSeconds() + self::STOP_TIMEOUT_SECONDS;

        foreach ($tenantIds as $tenantId) {
            while ($this->workers[$tenantId]->isRunning() && $this->monotonicSeconds() < $deadline) {
                usleep(50_000);
            }

            $this->workers[$tenantId]->stop(0); // a no-op unless the deadline passed
            unset($this->workers[$tenantId], $this->startedAt[$tenantId]);
            $this->info(sprintf('lanes:supervise: worker stopped for tenant %s.', $tenantId));
        }
    }

    /** @return list<string>|null null = the database cannot say right now */
    private function activeTenantIds(): ?array
    {
        try {
            $ids = PlatformConnection::run(
                PlatformActor::ReconciliationJob,
                'lanes supervisor: enumerate active tenants',
                static fn (): array => array_values(DB::connection(PlatformConnection::NAME)
                    ->table('tenants')
                    ->where('state', TenantState::Active->value)
                    ->orderBy('id')
                    ->pluck('id')
                    ->filter(static fn (mixed $id): bool => is_string($id))
                    ->all()),
            );
        } catch (QueryException $e) {
            $state = is_string($e->errorInfo[0] ?? null) ? $e->errorInfo[0] : (string) $e->getCode();
            // Undefined table, starting up / shutting down, no database yet, no connection.
            $notReady = in_array($state, ['42P01', '57P01', '57P03', '3D000'], true) || str_starts_with($state, '08');

            if (! $notReady) {
                throw $e;
            }

            if (! $this->waitingAnnounced) {
                $this->warn(sprintf('lanes:supervise: tenant list not readable yet (%s) — waiting.', $state));
                $this->waitingAnnounced = true;
            }

            return null;
        }

        $this->waitingAnnounced = false;

        return $ids;
    }

    /** A duration, never a point in time — nothing here orders or stamps data (C-11). */
    private function monotonicSeconds(): float
    {
        return hrtime(true) / 1e9;
    }
}
