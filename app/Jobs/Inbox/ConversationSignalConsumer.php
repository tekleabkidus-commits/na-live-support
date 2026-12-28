<?php

declare(strict_types=1);

namespace App\Jobs\Inbox;

use App\Domain\Conversations\Realtime\RealtimePusher;
use App\Jobs\OutboxConsumer;
use Illuminate\Support\Facades\DB;

/**
 * Doc 04 FR-25 / Doc 07 FR-04, SEC-01: "something changed in this conversation" for the
 * staff who have it open.
 *
 * IDS ONLY. The page fetches the content through the ordinary thread route, which checks
 * the reader's rights at that moment — so a signal that reaches someone who just lost
 * their rights tells them nothing. That is why the payload is BUILT here from named ids
 * and never copied from the event.
 *
 * N-04: internal notes travel this road too, and only this one. RealtimePusher's
 * conversation channel admits the staff guard alone; the visitor's channels belong to
 * WebchatPusher, which this class does not know.
 */
final class ConversationSignalConsumer extends OutboxConsumer
{
    protected function queueFamily(): string
    {
        return 'broadcasts';
    }

    public function handle(RealtimePusher $pusher): int
    {
        /** @var object{name: string, payload: string}|null $event */
        $event = DB::table('events')->where('id', $this->eventId)->first(['name', 'payload']);
        if ($event === null) {
            return 0;
        }
        /** @var array<string, mixed> $payload */
        $payload = json_decode($event->payload, true, 16, JSON_THROW_ON_ERROR);
        $conversationId = $payload['conversation_id'] ?? null;
        if (! is_string($conversationId)) {
            return 0;
        }

        $ids = ['conversation_id' => $conversationId];
        foreach (['message_id', 'ticket_id'] as $key) {
            if (is_string($payload[$key] ?? null)) {
                $ids[$key] = $payload[$key];
            }
        }
        $pusher->toConversation($conversationId, $event->name, $ids);

        return 1;
    }
}
