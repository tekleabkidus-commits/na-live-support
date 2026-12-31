<?php

declare(strict_types=1);

namespace App\Domain\Reports\Sources;

use App\Domain\Tickets\Metrics\MetricExclusion;
use Illuminate\Support\Facades\DB;

/** BR-02 for things that hang on a chat and not on a ticket: sandbox chats and chats that are only spam never count. */
final class Countable
{
    public function __construct(private readonly MetricExclusion $exclusion) {}

    public function chat(string $conversationId): bool
    {
        return DB::selectOne('SELECT 1 AS yes FROM conversations c WHERE c.id = ? AND '.$this->exclusion->includedSql("'open'", 'c.id')."
                AND (NOT EXISTS (SELECT 1 FROM tickets t WHERE t.conversation_id = c.id AND t.status = 'spam')
                     OR EXISTS (SELECT 1 FROM tickets t WHERE t.conversation_id = c.id AND t.status <> 'spam'))", [$conversationId]) !== null;
    }
}
