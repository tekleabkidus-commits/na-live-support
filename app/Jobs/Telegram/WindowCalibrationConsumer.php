<?php

declare(strict_types=1);

namespace App\Jobs\Telegram;

use App\Domain\Conversations\Adapters\DeliveryFailureReason;
use App\Domain\Telegram\Window\WindowCalibration;
use App\Jobs\OutboxConsumer;
use Illuminate\Support\Facades\DB;

/**
 * FR-21/EC-14 (ADR 0011 durable consumer): a reply that Telegram refused because the window was closed, while ours
 * was still open, tightens that window. A reason the adapter worked out by itself (EC-08) teaches nothing.
 *
 * C-09: one observation for each refused message, in one transaction with what follows from it.
 */
final class WindowCalibrationConsumer extends OutboxConsumer
{
    protected function queueFamily(): string
    {
        return 'automation';
    }

    public function handle(WindowCalibration $calibration): void
    {
        /** @var object{name: string, payload: string}|null $event */
        $event = DB::table('events')->where('id', $this->eventId)->first(['name', 'payload']);
        if ($event === null || $event->name !== 'message.failed') {
            return;
        }

        /** @var array{message_id: string, conversation_id: string, reason?: string} $payload */
        $payload = json_decode($event->payload, true, 512, JSON_THROW_ON_ERROR);
        if (($payload['reason'] ?? null) !== DeliveryFailureReason::WindowExpired->value
            || DB::table('conversations')->where('id', $payload['conversation_id'])->value('channel') !== 'telegram'
            || DB::table('messages')->where('id', $payload['message_id'])->whereRaw("(delivery_error->>'foreseen') IS NULL")->doesntExist()) {
            return;
        }

        $calibration->learnFromRefusal($payload['message_id']);
    }
}
