<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Inbox\ReadModels\ListProjector;
use App\Jobs\Inbox\FollowSearchMessages;
use App\Jobs\Inbox\IndexSearchDocuments;
use App\Support\Tenancy\PlatformActor;
use App\Support\Tenancy\PlatformConnection;
use App\Support\Tenancy\RunsWithinTenant;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Doc 07 T-04: queues the indexer once for every ticket, so that all documents hold the present
 * assignee and department; and once for every message that was ever edited or deleted (Doc 04 BR-03), so that search
 * shows its present text, or nothing. Safe to run again (C-09).
 */
final class InboxSearchRefresh extends Command
{
    use RunsWithinTenant;

    protected $signature = 'inbox:search-refresh {--tenant= : one tenant id (default: every active tenant)}
                            {--messages : only the edited and deleted messages, and the ticket lines that can show them}';

    protected $description = 'T-04: queue the search indexer for every ticket (assignee and department of all documents) and every edited or deleted message';

    public function handle(ListProjector $projector): int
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

        // The messages first, for every company: they are few, and the tickets behind them can take hours.
        foreach ($tenantIds as $tenantId) {
            [$messages, $lines] = $this->withinTenant($tenantId, fn (): array => $this->messages($tenantId, $projector));
            $this->line("{$tenantId}: {$messages} edited or deleted message(s) queued, {$lines} ticket line(s) read again");
        }
        if ($this->option('messages')) {
            $this->info('inbox:search-refresh complete: the "search" queue does the work');

            return self::SUCCESS;
        }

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

    /**
     * Doc 04 BR-03 / FR-11 / FR-21: what the thread no longer shows, or shows with another text.
     *
     * @return array{0: int, 1: int} messages queued for the search, rows of the ticket lists read again
     */
    private function messages(string $tenantId, ListProjector $projector): array
    {
        $changed = 0;
        $ids = DB::table('messages')->where('kind', '!=', 'note')
            ->where(static fn (Builder $q): Builder => $q->whereNotNull('deleted_at')->orWhereNotNull('edited_at'))->select('id');
        foreach ($ids->cursor()->pluck('id')->chunk(200) as $chunk) {
            /** @var list<string> $some */
            $some = array_values($chunk->all());
            FollowSearchMessages::dispatch($tenantId, $some);
            $changed += count($some);
        }

        /** @var list<string> $rows */
        $rows = DB::table('ticket_list_items')->whereIn('conversation_id', DB::table('messages')->select('conversation_id')
            ->where(static fn (Builder $q): Builder => $q->whereNotNull('deleted_at')->orWhereNotNull('edited_at')->orWhere('quarantined', true)))
            ->pluck('ticket_id')->all();
        foreach ($rows as $ticketId) {
            $projector->rereadText($ticketId);
        }

        return [$changed, count($rows)];
    }
}
