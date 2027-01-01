<?php

declare(strict_types=1);

namespace App\Console\Commands\Audit;

use App\Domain\Audit\Anchors\AnchorSeals;
use Illuminate\Console\Command;

/** Brings waiting seals to the outside anchor (Doc 17 FR-12, FS-04). Does nothing while no anchor is configured. */
final class AuditAnchorCommand extends Command
{
    protected $signature = 'audit:anchor';

    protected $description = 'Write waiting daily seals to the configured outside anchor (Doc 17 FR-12)';

    public function handle(AnchorSeals $anchors): int
    {
        $done = $anchors->run();
        $this->info(sprintf('audit:anchor: %d anchored, %d still waiting', $done['anchored'], $done['waiting']));

        return self::SUCCESS;
    }
}
