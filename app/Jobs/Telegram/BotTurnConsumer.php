<?php

declare(strict_types=1);

namespace App\Jobs\Telegram;

use App\Domain\Conversations\Inbound\SelfService;
use App\Domain\Telegram\Direct\BotTurn;
use App\Jobs\OutboxConsumer;
use Illuminate\Support\Facades\DB;

/**
 * message.received → the bot answers what its self-service took (Doc 05 FR-25/FR-27, ADR 0082).
 * Every other message, of any channel, is none of its business.
 */
final class BotTurnConsumer extends OutboxConsumer
{
    public function handle(BotTurn $bot): void
    {
        $payload = DB::table('events')->where('id', $this->eventId)->where('name', 'message.received')->value('payload');
        $event = is_string($payload) ? json_decode($payload, true) : null;
        $messageId = is_array($event) ? ($event['message_id'] ?? null) : null;

        if (is_string($messageId) && SelfService::markOf($messageId) !== null) {
            $bot->answer($messageId);
        }
    }

    protected function queueFamily(): string
    {
        return 'telegram-in';
    }
}
