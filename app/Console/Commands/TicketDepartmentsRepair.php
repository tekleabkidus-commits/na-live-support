<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Inbox\ReadModels\ListProjector;
use App\Domain\Tickets\Placement\DepartmentRepair;
use App\Jobs\Customers\RefreshCustomerSearch;
use App\Jobs\Inbox\IndexSearchDocuments;
use App\Support\Tenancy\PlatformActor;
use App\Support\Tenancy\PlatformConnection;
use App\Support\Tenancy\RunsWithinTenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One-time, by hand, after the deploy that made placement fill the department: old tickets get the
 * department of their queue (DepartmentRepair), then every COPY of it is refreshed — the list row
 * and its cached views, the ticket search, the customer search.
 *
 * Safe to run twice, and after an interruption: a filled ticket is not empty any more, and a copy
 * is refreshed as long as the list row differs from its ticket. The search jobs are queued BEFORE
 * the row is corrected, and wait a minute: a run that stops in between leaves the row different,
 * so the next run queues them again. The customer search is also queued right after each fill,
 * because a live event may correct the row before this command reaches it.
 *
 * EVERY company, a suspended one too: its tickets must be right on the day it comes back.
 */
final class TicketDepartmentsRepair extends Command
{
    use RunsWithinTenant;

    private const SEARCH_DELAY_SECONDS = 60;

    protected $signature = 'tickets:repair-departments {--tenant= : one tenant id (default: every tenant, suspended ones too)}';

    protected $description = 'One-time: give old tickets the department of their queue, and refresh the lists and the search';

    public function handle(DepartmentRepair $repair, ListProjector $projector): int
    {
        $only = $this->option('tenant');
        /** @var list<string> $tenantIds */
        $tenantIds = is_string($only) && $only !== '' ? [$only] : PlatformConnection::run(
            PlatformActor::ReconciliationJob,
            'department repair: list every tenant (ids only)',
            static fn (): array => DB::connection(PlatformConnection::NAME)->table('tenants')->orderBy('id')->pluck('id')->all(),
        );

        $failed = 0;
        foreach ($tenantIds as $tenantId) {
            try {
                $this->withinTenant($tenantId, function () use ($tenantId, $repair, $projector): void {
                    $filled = 0;
                    /** @var array<string, true> $queued customers whose search refresh is queued already */
                    $queued = [];
                    while (($chunk = $repair->fillChunk())['filled'] > 0) {
                        $filled += $chunk['filled'];
                        foreach ($chunk['customer_ids'] as $customerId) {
                            $this->refreshCustomer($tenantId, $customerId, $queued);
                        }
                    }
                    $refreshed = $this->refreshCopies($tenantId, $projector, $queued);
                    $left = $repair->leftAlone();

                    $this->line(sprintf(
                        'tenant %s: filled %d, refreshed %d, left alone: %d in the gambling-help queue, %d in a deleted queue, %d in no queue',
                        $tenantId, $filled, $refreshed, $left['gambling_help'], $left['deleted_queue'], $left['no_queue'],
                    ));
                });
            } catch (Throwable $e) {
                $failed++;
                Log::error('tickets:repair-departments failed for one tenant', ['tenant_id' => $tenantId, 'exception' => $e::class, 'error' => $e->getMessage()]);
                $this->error(sprintf('tenant %s FAILED (%s) — the other tenants go on; run the command again', $tenantId, $e::class));
            }
        }

        $this->info(sprintf('tickets:repair-departments finished: %d tenant(s), %d failed', count($tenantIds), $failed));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** @param array<string, true> $queued */
    private function refreshCustomer(string $tenantId, string $customerId, array &$queued): void
    {
        if (! isset($queued[$customerId])) {
            dispatch(new RefreshCustomerSearch($tenantId, $customerId))->delay(self::SEARCH_DELAY_SECONDS);
            $queued[$customerId] = true;
        }
    }

    /**
     * @param  array<string, true>  $queued
     * @return int tickets whose list row did not carry the ticket's department
     */
    private function refreshCopies(string $tenantId, ListProjector $projector, array $queued): int
    {
        $refreshed = 0;
        $after = '00000000-0000-0000-0000-000000000000';
        while (true) {
            /** @var list<object{id: string, customer_id: string|null}> $stale */
            $stale = DB::table('tickets as t')->leftJoin('ticket_list_items as li', 'li.ticket_id', '=', 't.id')
                ->whereNotNull('t.department_id')->whereNotNull('t.queue_id')
                ->whereRaw('li.department_id IS DISTINCT FROM t.department_id')
                ->where('t.id', '>', $after)->orderBy('t.id')->limit(DepartmentRepair::CHUNK)
                ->get(['t.id', 't.customer_id'])->all();
            if ($stale === []) {
                return $refreshed;
            }
            foreach ($stale as $ticket) {
                dispatch(new IndexSearchDocuments($tenantId, $ticket->id))->delay(self::SEARCH_DELAY_SECONDS);
                if ($ticket->customer_id !== null) {
                    $this->refreshCustomer($tenantId, $ticket->customer_id, $queued);
                }
                $projector->recomputeTicket($ticket->id);
                $after = $ticket->id;
                $refreshed++;
            }
        }
    }
}
