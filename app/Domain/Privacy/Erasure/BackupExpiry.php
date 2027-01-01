<?php

declare(strict_types=1);

namespace App\Domain\Privacy\Erasure;

use Carbon\CarbonImmutable;

/**
 * When the last backup that still holds the erased data is gone (Doc 17 BR-03). Nobody edits a
 * backup, so an honest report names this day instead of claiming that everything is gone now.
 *
 * Doc 18 FR-26 will register every backup with its own expiry. Until then the day comes from how
 * long backups are kept (`audit.privacy.backup_expiry_days`), and the report says so.
 */
final class BackupExpiry
{
    public function fullyExpiredBy(CarbonImmutable $erasedAt): CarbonImmutable
    {
        return $erasedAt->addDays($this->days());
    }

    public function days(): int
    {
        return config()->integer('audit.privacy.backup_expiry_days');
    }
}
