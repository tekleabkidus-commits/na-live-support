<?php

declare(strict_types=1);

namespace App\Domain\Inbox\ReadModels;

use App\Models\Conversation;
use App\Models\TicketListItem;
use App\Models\User;
use App\Support\Rbac\Scopes\ScopeSets;
use Illuminate\Support\Str;

/** The conversation of an address, when one of its tickets is in the person's scope (Doc 07 BR-03). Else null: a 404, whatever the reason (C-10). */
final class ConversationInScope
{
    public function __construct(private readonly ScopeSets $scopes) {}

    public function find(User $user, string $conversationId): ?Conversation
    {
        $conversation = Str::isUuid($conversationId) ? Conversation::query()->find($conversationId) : null;
        if ($conversation === null) {
            return null;
        }

        $tickets = TicketListItem::query()->where('conversation_id', $conversation->identifier());
        $this->scopes->apply($tickets, 'tickets', $user, ListReadModel::columns());

        return $tickets->exists() ? $conversation : null;
    }
}
