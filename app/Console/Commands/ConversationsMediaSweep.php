<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Conversations\Media\PendingMediaSweep;
use App\Support\Tenancy\VisitsActiveTenants;
use Illuminate\Console\Command;

/**
 * The 1-minute sweep for a customer's file that nobody is bringing in any more (PendingMediaSweep has
 * the reasoning). One pass per invocation; the scheduler provides the cadence.
 *
 * COST OF A RUN THAT FINDS NOTHING: one read of a partial index that holds only the files that are not
 * at their end.
 */
final class ConversationsMediaSweep extends Command
{
    use VisitsActiveTenants;

    protected $signature = 'conversations:media-sweep {--limit=50 : files per company in one run, oldest first}';

    protected $description = 'Send a customer\'s file that nobody is bringing in any more through its job again (Doc 04 FR-10, FS-02)';

    public function handle(PendingMediaSweep $sweep): int
    {
        $limit = (int) $this->option('limit');
        $total = 0;

        $failed = $this->visitActiveTenants(
            'media sweep: tenants with a file that is not at its end',
            PendingMediaSweep::TENANTS_WITH_OPEN_MEDIA,
            static function () use ($sweep, $limit, &$total): void {
                $total += $sweep->sweep($limit);
            },
        );

        $this->info(sprintf('%d file(s) sent in again', $total));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
