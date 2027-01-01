<?php

declare(strict_types=1);

namespace App\Domain\Telegram\Inbound;

use App\Domain\Modules\ModuleGate;
use App\Domain\Modules\ParkedWork;
use App\Jobs\Modules\ReleaseParkedWork;
use App\Jobs\Telegram\RouteTelegramUpdate;
use Ramsey\Uuid\Uuid;

/**
 * What the router does with an update while a module is off (Doc 16 FR-12; Doc 05's
 * acknowledge-and-park contract). Telegram had its answer at the webhook already, so it never
 * sends the update again: it waits here, whole, and runs in order when the module is back.
 *
 *  - Telegram off: everything waits, a new account connection too.
 *  - Voice messages off: only a message that carries a voice or a round video waits (B6-S13 L07), and a change of its caption behind it.
 */
final class WhileSwitchedOff
{
    public function __construct(private readonly ModuleGate $gate, private readonly ParkedWork $parked) {}

    /** @param array<string, mixed> $update */
    public function parks(string $botId, array $update, ?string $receivedAt): bool
    {
        // One name for one update, however often it is delivered (C-09).
        $updateId = $update['update_id'] ?? null;
        $eventId = Uuid::uuid5(Uuid::NAMESPACE_URL, 'telegram:'.$botId.':'.(is_scalar($updateId) ? (string) $updateId : json_encode($update)))->toString();

        $key = $this->gate->holds(RouteTelegramUpdate::class, $eventId);
        if ($key === 'voice.enabled' && ! self::carriesVoice($update)) {
            $key = null;
        }
        if ($key === null) {
            return false;
        }

        $this->parked->park($key, RouteTelegramUpdate::class, $eventId, ['bot' => $botId, 'update' => $update, 'received_at' => $receivedAt]);
        if ($this->gate->runs($key)) {
            ReleaseParkedWork::dispatch($key);
        }

        return true;
    }

    /** @param array<string, mixed> $update */
    private static function carriesVoice(array $update): bool
    {
        $message = $update['message'] ?? $update['business_message'] ?? $update['edited_message'] ?? $update['edited_business_message'] ?? null;

        return is_array($message) && (isset($message['voice']) || isset($message['video_note']));
    }
}
