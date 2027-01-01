<?php

declare(strict_types=1);

namespace App\Jobs\Ai;

use App\Jobs\OutboxConsumer;
use App\Models\Message;
use Illuminate\Support\Facades\DB;

/**
 * The shared shape of Doc 09's media-hook consumers (FR-05 over Doc 04
 * T-05): event -> message -> media item, with the C-09 already-processed
 * check on the item's own ref key.
 */
abstract class MediaHookConsumer extends OutboxConsumer
{
    /** @return array{0: Message, 1: int, 2: array<string, mixed>}|null */
    protected function mediaContext(string $expectedEvent): ?array
    {
        /** @var object{name: string, payload: string}|null $event */
        $event = DB::table('events')->where('id', $this->eventId)->first();
        if ($event === null || $event->name !== $expectedEvent) {
            return null;
        }

        $payload = json_decode($event->payload, true);
        if (! is_array($payload) || ! is_string($payload['message_id'] ?? null) || ! is_numeric($payload['index'] ?? null)) {
            return null;
        }

        $message = Message::query()->find($payload['message_id']);
        // Only what a customer sent and did not take back; a blocked customer's message goes nowhere (Doc 04 FR-11).
        if ($message === null || $message->author_type !== 'customer' || $message->quarantined || $message->deleted_at !== null) {
            return null;
        }

        $index = (int) $payload['index'];
        $media = $message->getAttribute('media');
        $item = is_array($media) && is_array($media[$index] ?? null) ? $media[$index] : null;
        if ($item === null) {
            return null;
        }

        // C-09: already processed — a redelivery changes nothing.
        $refKey = $expectedEvent === 'media.needs_transcript' ? 'transcript_ref' : 'ocr_ref';
        if (($item[$refKey] ?? null) !== null) {
            return null;
        }

        /** @var array<string, mixed> $item */
        return [$message, $index, $item];
    }

    protected function queueFamily(): string
    {
        return 'ai';
    }
}
