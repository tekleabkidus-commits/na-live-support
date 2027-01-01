<?php

declare(strict_types=1);

namespace App\Console\Commands\Settings;

use App\Domain\Modules\ModuleSwitches;
use App\Domain\Modules\ParkedWork;
use App\Domain\Telegram\Inbound\EarlyDeletions;
use App\Jobs\Modules\ReleaseParkedWork;
use App\Support\Tenancy\VisitsActiveTenants;
use Illuminate\Console\Command;

/**
 * The safety net under a switch that was turned on again (Doc 16 FR-12): the flip starts the
 * release itself; if that job was lost, or a piece was parked in the same second, the work
 * would wait for the next flip. Nothing happens for a switch that is still off.
 */
final class ReleaseParkedModuleWork extends Command
{
    use VisitsActiveTenants;

    protected $signature = 'modules:release-parked {--tidy : once a day: remove what was handed out long ago}';

    protected $description = 'Hand out the work that waited behind a module that is on again (Doc 16 FR-12)';

    public function handle(ParkedWork $parked, ModuleSwitches $switches, EarlyDeletions $early): int
    {
        if ($this->option('tidy')) {
            $failed = $this->visitActiveTenants(
                'Doc 16 FR-12: companies with work that was handed out long ago',
                'SELECT tenant_id FROM parked_module_work UNION SELECT tenant_id FROM early_message_deletions',
                static function () use ($parked, $early): void {
                    $parked->forgetHandedOut();
                    $early->forgetOld();
                },
            );

            return $failed === 0 ? self::SUCCESS : self::FAILURE;
        }

        $failed = $this->visitActiveTenants(
            'Doc 16 FR-12: companies with work that waited behind a switch',
            'SELECT tenant_id FROM parked_module_work WHERE handed_out_at IS NULL',
            function () use ($parked, $switches): void {
                foreach (array_keys($parked->counts()) as $key) {
                    if ($switches->letsThrough($key)) {
                        ReleaseParkedWork::dispatch($key);
                    }
                }
            },
        );

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
