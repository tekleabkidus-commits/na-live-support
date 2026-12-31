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
        return DB::selectOne('SELECT 1 AS yes FROM conversations c WHERE c.id = ? AND '.$this->chatSql('c.id'), [$conversationId]) !== null;
    }

    /** The same as a condition on a column that holds the chat's id. */
    public function chatSql(string $column): string
    {
        return $this->exclusion->includedSql("'open'", $column)."
                AND (NOT EXISTS (SELECT 1 FROM tickets sx WHERE sx.conversation_id = {$column} AND sx.status = 'spam')
                     OR EXISTS (SELECT 1 FROM tickets sx WHERE sx.conversation_id = {$column} AND sx.status <> 'spam'))";
    }
}
