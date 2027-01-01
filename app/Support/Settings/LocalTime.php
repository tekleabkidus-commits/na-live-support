<?php

declare(strict_types=1);

namespace App\Support\Settings;

use Carbon\CarbonImmutable;

/**
 * A database time as a person of this company reads it: their clock, their language
 * (NFR-08/C-03: stored in UTC, turned into local time only for the eye).
 */
final class LocalTime
{
    public function __construct(private readonly SettingsRepository $settings) {}

    public function zone(): string
    {
        $zone = $this->settings->get('tenant.display_timezone');

        return is_string($zone) && $zone !== '' ? $zone : 'UTC';
    }

    /** "14 Jun, 21:10", with the year only when it is another one. */
    public function stamp(string|int $time): string
    {
        $at = $this->at($time);
        $now = CarbonImmutable::now($this->zone());

        return $at->translatedFormat($at->year === $now->year ? 'j M, H:i' : 'j M Y, H:i');
    }

    public function clock(string|int $time): string
    {
        $at = $this->at($time);

        return $at->isSameDay(CarbonImmutable::now($this->zone())) ? $at->format('H:i') : $this->stamp($time);
    }

    /** "15 minutes", without "ago": the sentence around it says that. */
    public function age(string|int $time): string
    {
        return $this->at($time)->diffForHumans(['syntax' => CarbonImmutable::DIFF_ABSOLUTE, 'parts' => 1, 'skip' => []]);
    }

    /** Today in the company's zone, for a file name. */
    public function day(): string
    {
        return CarbonImmutable::now($this->zone())->format('Y-m-d');
    }

    private function at(string|int $time): CarbonImmutable
    {
        $at = is_int($time) ? CarbonImmutable::createFromTimestampUTC($time) : CarbonImmutable::parse($time, 'UTC');

        return $at->setTimezone($this->zone())->settings(['locale' => app()->getLocale()]);
    }
}
