<?php

declare(strict_types=1);

namespace App\Domain\Settings;

use App\Support\Quota\Quota;
use App\Support\Quota\QuotaMeter;
use App\Support\Settings\SettingsRepository;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * What a company used of what its plan allows (Doc 16 FR-08, Doc 01 NFR-06; B6-S11 J15). One
 * alert mark for every bar. A counter that cannot be read says so and never shows a zero.
 */
final class QuotaBars
{
    private const DIVIDE = ['storage_gb' => 1024 ** 3];

    public function __construct(private readonly QuotaMeter $meter, private readonly SettingsRepository $settings) {}

    public function mark(): int
    {
        $mark = $this->settings->get('quota.alert_threshold_percent');

        return is_int($mark) ? $mark : 80;
    }

    /** @return list<array{key: string, label: string, said: ?string, percent: ?float, state: 'fine'|'past'|'full'|'unknown'}> */
    public function all(): array
    {
        $bars = [];
        foreach (Quota::cases() as $quota) {
            $label = (string) __('settings.quota.'.$quota->value);
            try {
                ['used' => $used, 'limit' => $limit] = $this->meter->headroom($quota);
            } catch (Throwable $e) {
                Log::warning('a quota cannot be read for the settings page', ['quota' => $quota->value, 'exception' => $e::class]);
                $bars[] = ['key' => $quota->value, 'label' => $label, 'said' => null, 'percent' => null, 'state' => 'unknown'];

                continue;
            }
            $percent = $limit > 0 ? min(100.0, round($used * 100 / $limit, 1)) : 100.0;
            $unit = self::DIVIDE[$quota->value] ?? 1;
            $say = static fn (int $n): string => $unit === 1 ? number_format($n) : rtrim(rtrim(number_format($n / $unit, 1), '0'), '.').' GB';
            $bars[] = [
                'key' => $quota->value, 'label' => $label,
                'said' => (string) __('settings.quota.of', ['used' => $say($used), 'limit' => $say($limit)]),
                'percent' => $percent,
                'state' => $percent >= 100 ? 'full' : ($percent >= $this->mark() ? 'past' : 'fine'),
            ];
        }

        return $bars;
    }
}
