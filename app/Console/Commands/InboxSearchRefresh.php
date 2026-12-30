<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\Inbox\IndexSearchDocuments;
use App\Support\Tenancy\PlatformActor;
use App\Support\Tenancy\PlatformConnection;
use App\Support\Tenancy\RunsWithinTenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Doc 07 T-04: queues the indexer once for every ticket, so that all documents hold the present
 * assignee and department. Safe to run again: the indexer writes only what differs (C-09).
 */
final class InboxSearchRefresh extends Command
{
    use RunsWithinTenant;

    protected $signature = 'inbox:search-refresh {--tenant= : one tenant id (default: every active tenant)}';

    protected $description = 'T-04: queue the search indexer for every ticket (assignee and department of all documents)';

    public function handle(): int
    {
        /** @var list<string> $tenantIds */
        $tenantIds = $this->option('tenant') !== null
            ? [(string) $this->option('tenant')]
            : PlatformConnection::run(
                PlatformActor::RetentionJob,
                'T-04 search refresh: enumerate active tenants',
                static fn (): array => DB::connection(PlatformConnection::NAME)
                    ->table('tenants')->where('state', 'active')->pluck('id')->all(),
            );

        foreach ($tenantIds as $tenantId) {
            $queued = $this->withinTenant($tenantId, static function () use ($tenantId): int {
                $queued = 0;
                foreach (DB::table('ticket_list_items')->select('ticket_id')->lazyById(500, 'ticket_id') as $row) {
                    /** @var object{ticket_id: string} $row */
                    IndexSearchDocuments::dispatch($tenantId, $row->ticket_id);
                    $queued++;
                }

                return $queued;
            });
            $this->line("{$tenantId}: {$queued} ticket(s) queued");
        }

        $this->info('inbox:search-refresh complete: the "search" queue does the work');

        return self::SUCCESS;
    }
}
