<?php

declare(strict_types=1);

namespace App\Support\Tenancy;

use App\Domain\Foundation\Tenancy\TenantState;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A scheduled command's walk over the tenants it has work for.
 *
 * The scheduler starts each command with NO tenant bound, and RLS answers a
 * cross-tenant question on the app connection with an error, not with rows. So the
 * list of tenants comes from the platform connection — ids only — and every tenant's
 * own work then runs on the app connection, inside that tenant.
 *
 * One tenant's failure is logged and the walk goes on: a broken tenant must not stop
 * the other tenants' sweeps. The caller exits non-zero when any tenant failed.
 */
trait VisitsActiveTenants
{
    use RunsWithinTenant;

    /**
     * @param  string  $reason  why the platform connection is opened (SEC-02's log line)
     * @param  string  $candidates  SQL yielding the ids of tenants with work to do
     * @param  Closure(): void  $work  runs once per tenant, with that tenant bound
     * @param  (Closure(): void)|null  $beforeEach  asked before each tenant, with none bound; what it throws
     *                                              ends the walk (RunsAlone::stillAlone)
     * @return int how many tenants failed
     */
    protected function visitActiveTenants(string $reason, string $candidates, Closure $work, ?Closure $beforeEach = null): int
    {
        /** @var list<object{id: string}> $tenants */
        $tenants = PlatformConnection::run(
            PlatformActor::ReconciliationJob,
            $reason,
            static fn (): array => DB::connection(PlatformConnection::NAME)->select(
                "SELECT id FROM tenants WHERE state = ? AND id IN ({$candidates}) ORDER BY id",
                [TenantState::Active->value],
            ),
        );

        $failed = 0;
        foreach ($tenants as $tenant) {
            $beforeEach?->__invoke();

            try {
                $this->withinTenant($tenant->id, $work);
            } catch (Throwable $e) {
                $failed++;
                Log::error('a scheduled command failed for one tenant', [
                    'metric' => 'scheduler.tenant_failed',
                    'command' => $this->getName(),
                    'tenant_id' => $tenant->id,
                    'exception' => $e::class,
                    'error' => $e->getMessage(),
                ]);
                $this->error(sprintf('%s: tenant %s failed (%s)', $this->getName(), $tenant->id, $e::class));
            }
        }

        return $failed;
    }
}
