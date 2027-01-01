<?php

declare(strict_types=1);

namespace App\Jobs\Inbox;

use App\Domain\Inbox\Search\MessageDocuments;
use App\Support\Tenancy\RunsWithinTenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Doc 04 BR-03 / FR-21: after an edit or a deletion the search follows the messages (MessageDocuments). It asks for
 * the present state, so a second run, or one that comes late, changes nothing (C-09).
 */
final class FollowSearchMessages implements ShouldQueue
{
    use Queueable, RunsWithinTenant;

    public int $tries = 5;

    /** @var list<int> seconds: the search server can be away for a while */
    public array $backoff = [10, 60, 300, 900];

    /** @param  list<string>  $messageIds */
    public function __construct(
        public readonly string $tenantId,
        public readonly array $messageIds,
    ) {
        $this->onQueue('search'); // ADR 0034: never the queue that puts new tickets into the lists
    }

    public function handle(MessageDocuments $documents): void
    {
        $this->withinTenant($this->tenantId, fn () => $documents->follow($this->messageIds));
    }
}
