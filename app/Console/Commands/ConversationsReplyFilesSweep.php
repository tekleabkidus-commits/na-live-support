<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Conversations\Files\ReplyFiles;
use App\Support\Tenancy\VisitsActiveTenants;
use Illuminate\Console\Command;

/** Removes files that were added to a reply and that nobody sent in time (ADR 0083). */
final class ConversationsReplyFilesSweep extends Command
{
    use VisitsActiveTenants;

    protected $signature = 'conversations:reply-files-sweep {--limit=200 : files per company in one run, oldest first}
        {--days='.ReplyFiles::KEPT_DAYS.' : how long a file waits}';

    protected $description = 'Remove files that were added to a reply and never sent (Doc 04 T-04, ADR 0083)';

    public function handle(ReplyFiles $files): int
    {
        $limit = (int) $this->option('limit');
        $days = max(0, (int) $this->option('days'));
        $total = 0;

        $failed = $this->visitActiveTenants(
            'reply files sweep: tenants with a file that nobody sent',
            ReplyFiles::tenantsWithFilesOlderThan($days),
            static function () use ($files, $limit, $days, &$total): void {
                $total += $files->sweep($limit, $days);
            },
        );

        $this->info(sprintf('%d file(s) removed', $total));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
