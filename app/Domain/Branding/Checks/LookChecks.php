<?php

declare(strict_types=1);

namespace App\Domain\Branding\Checks;

use App\Domain\Branding\ThemePayload;

/**
 * The gate a look passes before it is published. Whoever asks has to expect that it cannot answer:
 * then it throws, and nothing is published (B7-S19 S06).
 *
 * @phpstan-import-type Payload from ThemePayload
 * @phpstan-import-type Report from ThemeChecks
 */
interface LookChecks
{
    /**
     * @param  Payload  $payload
     * @return Report
     */
    public function of(array $payload): array;
}
