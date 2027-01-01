<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Outbound;

use App\Domain\Conversations\Adapters\DeliverableKind;
use App\Domain\Conversations\Adapters\DeliverablePayload;
use App\Domain\Conversations\Adapters\OutboundMedia;
use App\Domain\Conversations\Messages\MessageKind;
use App\Models\Message;

/**
 * What of a stored message goes to the channel. The last gate of SEC-04: a file whose item does not say
 * `clean`, or has no stored object, gives no payload, whatever wrote the row.
 */
final class MessagePayload
{
    public static function of(Message $message): ?DeliverablePayload
    {
        if ($message->kindEnum() === MessageKind::Text) {
            return DeliverablePayload::textWithMeta((string) $message->body, $message->channel_meta ?? []);
        }

        $item = $message->media[0] ?? [];
        $int = static fn (mixed $value): ?int => is_int($value) ? $value : null;

        if (count($message->media) !== 1 || ($item['scan_status'] ?? null) !== 'clean' || ! is_string($item['storage_key'] ?? null)) {
            return null;
        }

        return DeliverablePayload::media(DeliverableKind::fromMessageKind($message->kindEnum()), new OutboundMedia(
            storageKey: $item['storage_key'],
            mime: is_string($item['mime'] ?? null) ? $item['mime'] : 'application/octet-stream',
            bytes: $int($item['bytes'] ?? null) ?? 0,
            width: $int($item['width'] ?? null),
            height: $int($item['height'] ?? null),
            durationSeconds: $int($item['duration_seconds'] ?? null),
            fileName: is_string($item['name'] ?? null) ? $item['name'] : null,
        ), $message->body);
    }
}
