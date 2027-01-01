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
use Illuminate\Support\Facades\DB;

/**
 * Doc 11 FR-03, once after the deploy that brought it: tickets that were placed in a queue before a
 * placement took the department along get the department of that queue. Their list rows, their search
 * documents and their customers' scope in search are read again. Safe to stop and to run again: it
 * goes through every ticket that lies in a queue and writes only what the present truth says.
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
            [$completed, $read] = $this->withinTenant($tenantId, static function () use ($tenantId, $placement, $list, $customers): array {
                $completed = $read = 0;
                foreach (DB::table('tickets')->whereNotNull('queue_id')->select(['id', 'customer_id'])->lazyById(500) as $row) {
                    /** @var object{id: string, customer_id: string|null} $row */
                    $completed += (int) $placement->completeDepartment($row->id);
                    $list->recomputeTicket($row->id);
                    IndexSearchDocuments::dispatch($tenantId, $row->id);
                    if ($row->customer_id !== null) {
                        $customers->writeFor($row->customer_id);
                    }
                    $read++;
                }

                return [$completed, $read];
            });
            $this->line("{$tenantId}: {$completed} ticket(s) got their department, {$read} read again");
        }

        $this->info('tickets:places-refresh complete: the "search" queue does the rest');

        return self::SUCCESS;
    }
}
