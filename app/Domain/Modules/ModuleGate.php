<?php

declare(strict_types=1);

namespace App\Domain\Modules;

use App\Support\Flags\FeatureRegistry;
use App\Support\Settings\SettingsRepository;

/**
 * The questions the rest of the platform asks about the switches (Doc 16 FR-12). One door,
 * so "off" means the same on a page, in the API, in a worker and in a channel.
 */
final class ModuleGate
{
    public function __construct(
        private readonly FeatureRegistry $flags,
        private readonly ModuleCatalog $catalog,
        private readonly ParkedWork $parked,
        private readonly SettingsRepository $settings,
    ) {}

    public function on(string $moduleKey): bool
    {
        return $this->flags->active($moduleKey);
    }

    /** Does work run behind this switch now? A module runs while it is on, a stop lets work run while it is off. */
    public function runs(string $key): bool
    {
        return $this->on($key) !== (($this->catalog->entry($key)['kind'] ?? null) === 'stop');
    }

    /** A channel whose module nobody registered is on: a switch that does not exist stops nothing. */
    public function channelOn(string $channel): bool
    {
        return $this->offModuleOf($channel) === null;
    }

    public function offModuleOf(string $channel): ?string
    {
        $module = $this->catalog->moduleOfChannel($channel);

        return $module === null || $this->on($module) ? null : $module;
    }

    /** B6-S16: "Hold all sends" holds everything the platform sends to customers, in every channel. */
    public function sendsHeld(): bool
    {
        return $this->settings->get('messaging.hold_all_sends') === true;
    }

    /**
     * Must this durable consumer wait? The answer is the switch it waits for, or null to run.
     * While work of the same module is still being let through, newer work queues up behind it:
     * a customer's second message must not overtake the first (EC-06). What waited behind a
     * stop is run by a person, later or never (B6-S16 P04), so there nothing queues up.
     *
     * @param  class-string  $consumer
     */
    public function holds(string $consumer, string $eventId): ?string
    {
        foreach ($this->catalog->switchesHolding($consumer) as $key => $holdsWhen) {
            if ($this->on($key) === $holdsWhen) {
                return $key;
            }
            if ($holdsWhen === false && $this->parked->anyWaiting($key) && ! $this->parked->wasReleased($consumer, $eventId)) {
                return $key;
            }
        }

        return null;
    }
}
