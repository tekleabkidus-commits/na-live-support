<?php

declare(strict_types=1);

namespace App\Domain\Webchat\Config;

use App\Support\Flags\FeatureRegistry;

/**
 * Doc 13 FR-16 / FR-19 — are voice notes offered on this widget? Yes when the platform flag is on, the widget's
 * own switch is on and the widget takes files at all. The config envelope, the loader and the frame's headers
 * ask this one place, so a visitor is never shown a recorder that the frame may not run.
 */
final class VoiceNotes
{
    public const FLAG = 'widget.voice_recording';

    public function __construct(private readonly FeatureRegistry $features) {}

    /** @param  array<string, mixed>  $config  the widget's live config (WidgetConfigReader) */
    public function offered(array $config): bool
    {
        $behavior = is_array($config['behavior'] ?? null) ? $config['behavior'] : [];

        return ($behavior['file_upload'] ?? true) === true
            && ($behavior['voice'] ?? true) === true
            && $this->features->active(self::FLAG);
    }
}
