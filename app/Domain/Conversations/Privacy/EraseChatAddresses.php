<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Privacy;

use App\Domain\Privacy\Erasure\ErasureScope;
use App\Domain\Privacy\Erasure\TableErasure;
use App\Domain\Privacy\Erasure\TableStep;

/**
 * The first stage: what connects the person to their chats. From here on a new message of theirs
 * begins a new customer, and nothing they write can land in a chat that is being emptied.
 *
 * A chat under a legal hold loses its address too, for the same reason; the address is written
 * down with the decision about the hold (ErasurePlanner::plan), because a hold keeps everything.
 */
final class EraseChatAddresses extends TableErasure
{
    public function stage(): string
    {
        return 'addresses';
    }

    protected function steps(ErasureScope $scope): array
    {
        $visitor = new TableStep('visitor_details', 'widget_visitor_contexts', $scope->conversations('x.conversation_id'));
        if (! $scope->full()) {
            return [$visitor];
        }

        return [
            $visitor,
            new TableStep('identities', 'telegram_acquisitions', 'x.external_chat_id = ANY('.$scope->texts(array_column($scope->addresses(), 'chat')).')'),
            new TableStep('identities', 'customer_identities', $scope->customers('x.customer_id')),
            new TableStep('chat_addresses', 'conversations', "({$scope->conversations('x.id')} OR {$scope->heldConversations('x.id')}) AND x.external_chat_id <> 'erased:' || x.id",
                "external_chat_id = 'erased:' || y.id, business_connection_id = NULL, state = 'blocked', open_ticket_id = NULL, reply_window_state = NULL, reply_window_expires_at = NULL"),
        ];
    }
}
