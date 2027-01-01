<?php

declare(strict_types=1);

namespace App\Jobs\Inbox;

use App\Domain\Inbox\Search\SearchIndex;
use App\Support\Tenancy\RunsWithinTenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Meilisearch\Endpoints\Indexes;
use Meilisearch\Exceptions\ApiException;

/**
 * Doc 04 BR-03: earlier words are for conversations.history.full alone. So when a message was changed or
 * taken back, search holds what it says now, or nothing. Reads the row, so it may run twice and in any order.
 */
final class RefreshMessageDocument implements ShouldQueue
{
    use Queueable, RunsWithinTenant;

    public int $tries = 3;

    public function __construct(
        public readonly string $tenantId,
        public readonly string $messageId,
    ) {
        $this->onQueue('search'); // ADR 0034
    }

    public function handle(SearchIndex $search): void
    {
        $this->withinTenant($this->tenantId, function () use ($search): void {
            $words = DB::table('messages')->where('id', $this->messageId)->whereNull('deleted_at')->value('body');
            $client = $search->client();
            $messages = $search->ensureMessages();
            if (is_string($words) && $words !== '') {
                if (! $this->holds($messages)) {
                    return; // not there yet: IndexSearchDocuments brings it with the words of that moment
                }
                /** @var array{taskUid: int} $task */
                $task = $messages->updateDocuments([['id' => $this->messageId, 'body' => $words]]);
            } else {
                /** @var array{taskUid: int} $task */
                $task = $messages->deleteDocument($this->messageId);
            }
            $client->waitForTask($task['taskUid']);
        });
    }

    private function holds(Indexes $messages): bool
    {
        try {
            $messages->getDocument($this->messageId, ['id']);

            return true;
        } catch (ApiException $e) {
            return $e->errorCode === 'document_not_found' ? false : throw $e;
        }
    }
}
