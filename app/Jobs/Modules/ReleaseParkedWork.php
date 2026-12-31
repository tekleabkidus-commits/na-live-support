<?php

declare(strict_types=1);

namespace App\Jobs\Modules;

use App\Domain\Modules\ModuleSwitches;
use App\Domain\Modules\ParkedWork;
use App\Jobs\OutboxConsumer;
use App\Jobs\Telegram\RouteTelegramUpdate;
use App\Support\Tenancy\TenantAware;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Doc 16 EC-06: the drain. Hands out what waited behind a switch, oldest first, a few
 * hundred at a time, and sends itself again until nothing waits. If the switch is turned
 * off meanwhile it stops, and the rest keeps waiting.
 */
final class ReleaseParkedWork implements ShouldQueue
{
    use Dispatchable, Queueable, TenantAware;

    public const CHUNK = 200;

    public int $tries = 3;

    public function __construct(public readonly string $featureKey)
    {
        $this->captureTenant();
        $this->onQueue('automation');
    }

    public function handle(ParkedWork $parked, ModuleSwitches $switches): void
    {
        if (! $switches->letsThrough($this->featureKey)) {
            return;
        }

        $taken = $parked->takeOldest($this->featureKey, self::CHUNK);
        foreach ($taken as $work) {
            $this->handOut($work['work_class'], $work['event_id'], $work['reference']);
            $parked->handedOut($work['id']);
        }

        if (count($taken) === self::CHUNK) {
            self::dispatch($this->featureKey);
        } elseif ($taken !== []) {
            Log::info('parked work handed out', ['metric' => 'flags.parked_released', 'feature' => $this->featureKey]);
        }
    }

    /**
     * @param  class-string  $class
     * @param  array<string, mixed>  $reference
     */
    private function handOut(string $class, string $eventId, array $reference): void
    {
        if (is_subclass_of($class, OutboxConsumer::class)) {
            dispatch(new $class($eventId));

            return;
        }
        if ($class === RouteTelegramUpdate::class && is_string($reference['bot'] ?? null)) {
            $update = is_array($reference['update'] ?? null) ? $reference['update'] : [];
            $receivedAt = $reference['received_at'] ?? null;
            /** @var array<string, mixed> $update */
            RouteTelegramUpdate::dispatch($reference['bot'], $update, is_string($receivedAt) ? $receivedAt : null);

            return;
        }
        // A class a later release took away: said, never thrown away in silence.
        Log::error('parked work has no worker any more', ['metric' => 'flags.parked_orphan', 'class' => $class, 'event_id' => $eventId]);
    }
}
