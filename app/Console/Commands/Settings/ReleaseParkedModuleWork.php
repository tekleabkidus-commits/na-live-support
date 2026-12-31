<?php

declare(strict_types=1);

namespace App\Console\Commands\Settings;

use App\Domain\Modules\ModuleSwitches;
use App\Domain\Modules\ParkedWork;
use App\Jobs\Modules\ReleaseParkedWork;
use Illuminate\Console\Command;

/**
 * The safety net under a switch that was turned on again (Doc 16 FR-12): the flip starts the
 * release itself; if that job was lost, or a piece was parked in the same second, the work
 * would wait for the next flip. Nothing happens for a switch that is still off.
 */
final class ReleaseParkedModuleWork extends Command
{
    use EachCompany;

    protected $signature = 'modules:release-parked';

    protected $description = 'Hand out the work that waited behind a module that is on again (Doc 16 FR-12)';

    public function handle(ParkedWork $parked, ModuleSwitches $switches): int
    {
        return $this->eachCompany(function () use ($parked, $switches): void {
            foreach (array_keys($parked->counts()) as $key) {
                if ($switches->letsThrough($key)) {
                    ReleaseParkedWork::dispatch($key);
                }
            }
        });
    }
}
