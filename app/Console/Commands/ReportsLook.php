<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Reports\Store\Projector;
use App\Domain\Reports\Store\Rhythm;
use App\Support\Tenancy\VisitsActiveTenants;
use Illuminate\Console\Command;

/** Doc 15 FR-04: once an hour, the numbers that change because time passes (Rhythm). */
final class ReportsLook extends Command
{
    use VisitsActiveTenants;

    protected $signature = 'reports:look';

    protected $description = 'Doc 15 FR-04: counts again what changed because time passed: silent chats, overdue receipts, working lines';

    public function handle(): int
    {
        $named = 0;
        $failed = $this->visitActiveTenants(
            'Doc 15 FR-04 hourly look: every tenant whose report store is filled',
            "SELECT tenant_id FROM report_state WHERE key = 'filled'",
            static function () use (&$named): void {
                $named += app(Rhythm::class)->look();
                app(Projector::class)->drain(20);
            },
        );
        $this->info(sprintf('reports:look: %d objects looked at again', $named));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
