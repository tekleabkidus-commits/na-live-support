<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Adapters;

use App\Models\Conversation;

/**
 * WHICH endpoint a conversation is answered from (Doc 05 T-02, FR-16, FR-19).
 *
 * One adapter instance serves every endpoint of its channel, so each outbound
 * call has to say which one it is for: the endpoint's id and, where the channel
 * has them, the business connection the customer wrote on. An adapter that is
 * not told must refuse (FS-03) — it can never guess a bot.
 *
 * One builder for all four outbound acts (send, edit, delete, typing). It copies
 * conversation columns and nothing else: no channel name is read here (N-20),
 * and an adapter with no use for a key ignores it.
 */
final class ChannelContext
{
    /** @return array{bot_id: string, business_connection_id: string|null} */
    public static function for(Conversation $conversation): array
    {
        $connectionId = $conversation->business_connection_id;

        return [
            'bot_id' => $conversation->channel_ref_id,
            'business_connection_id' => $connectionId === '' ? null : $connectionId,
        ];
    }
}
