<?php

declare(strict_types=1);

namespace App\Jobs\Telegram;

use App\Domain\Telegram\Direct\HandoffRequest;
use App\Jobs\OutboxConsumer;
use Illuminate\Support\Facades\DB;

/**
 * telegram.handoff_requested → a ticket for a person, once (Doc 05 FR-25, Doc 09 FR-12). On the
 * `ai` family like every other handoff: the ticket's summary may ask the AI.
 */
final class HandoffRequestedConsumer extends OutboxConsumer
{
    public function handle(HandoffRequest $request): void
    {
        $payload = DB::table('events')->where('id', $this->eventId)->where('name', 'telegram.handoff_requested')->value('payload');
        $event = is_string($payload) ? json_decode($payload, true) : null;
        if (! is_array($event) || ! is_string($event['conversation_id'] ?? null)) {
            return;
        }

        $request->carryOut(
            $this->eventId,
            $event['conversation_id'],
            is_string($event['message_id'] ?? null) ? $event['message_id'] : null,
            is_string($event['form_checkpoint_id'] ?? null) ? $event['form_checkpoint_id'] : null,
        );
    }

    protected function queueFamily(): string
    {
        return 'ai';
    }
}
