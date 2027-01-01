<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Customers\Search\CustomerSearchDocuments;
use App\Domain\Inbox\ReadModels\ListProjector;
use App\Domain\Tickets\Placement\PlaceInQueue;
use App\Jobs\Inbox\IndexSearchDocuments;
use App\Support\Tenancy\PlatformActor;
use App\Support\Tenancy\PlatformConnection;
use App\Support\Tenancy\RunsWithinTenant;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Doc 11 FR-03, once after the deploy that brought it: tickets that were placed in a queue before a
 * placement took the department along get the department of that queue. Their list rows, their search
 * documents and their customers' scope in search are read again. Safe to stop and to run again: it
 * goes on with the tickets that are not done, and writes only what the present truth says.
 *
 * Not a migration: the rows are the tenants' own (row-level security), and list and search follow them.
 */
final class TicketPlacesRefresh extends Command
{
    use RunsWithinTenant;

    protected $signature = 'tickets:places-refresh {--tenant= : one tenant id (default: every active tenant)}';

    protected $description = 'Doc 11 FR-03: tickets that lie in a queue get that queue\'s department, in the list and in search too';

    public function handle(PlaceInQueue $placement, ListProjector $list, CustomerSearchDocuments $customers): int
    {
        /** @var list<string> $tenantIds */
        $tenantIds = $this->option('tenant') !== null
            ? [(string) $this->option('tenant')]
            : PlatformConnection::run(
                PlatformActor::RetentionJob,
                'FR-03 ticket places: enumerate active tenants',
                static fn (): array => DB::connection(PlatformConnection::NAME)
                    ->table('tenants')->where('state', 'active')->pluck('id')->all(),
            );

        foreach ($tenantIds as $tenantId) {
            [$completed, $read] = $this->withinTenant($tenantId, function () use ($tenantId, $placement, $list, $customers): array {
                $completed = $read = 0;
                foreach ($this->unfinished()->lazyById(500, 't.id', 'id') as $row) {
                    /** @var object{id: string, customer_id: string|null, department_id: string|null, listed_department_id: string|null} $row */
                    $completed += (int) $placement->completeDepartment($row->id);
                    // Search goes by the department alone: a ticket whose list row has the right one is right there too.
                    if ($row->department_id === null || $row->department_id !== $row->listed_department_id) {
                        IndexSearchDocuments::dispatch($tenantId, $row->id);
                        if ($row->customer_id !== null) {
                            $customers->writeFor($row->customer_id);
                        }
                    }
                    $list->recomputeTicket($row->id); // last: a right list row means that all of this was done
                    $read++;
                }

                return [$completed, $read];
            });
            $this->line("{$tenantId}: {$completed} ticket(s) got their department, {$read} read again");
        }

        $this->info('tickets:places-refresh complete: the "search" queue does the rest');

        return self::SUCCESS;
    }

    /** Tickets that lie in a queue and whose row or list row does not say so yet (a list row never names a gambling-help queue). */
    private function unfinished(): Builder
    {
        return DB::table('tickets as t')
            ->join('queues as q', 'q.id', '=', 't.queue_id')
            ->leftJoin('ticket_list_items as li', 'li.ticket_id', '=', 't.id')
            ->where(static fn (Builder $row): Builder => $row->whereNull('t.department_id')
                ->orWhereRaw('li.department_id IS DISTINCT FROM t.department_id')
                ->orWhereRaw('li.queue_id IS DISTINCT FROM CASE WHEN q.is_rg THEN NULL ELSE t.queue_id END'))
            ->select(['t.id', 't.customer_id', 't.department_id', 'li.department_id as listed_department_id']);
    }
}
