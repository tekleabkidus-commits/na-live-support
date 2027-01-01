<?php

declare(strict_types=1);

namespace App\Console\Commands\Privacy;

use App\Jobs\Privacy\RunErasure;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\VisitsActiveTenants;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Hands an approved erasure to the queue again when it has not moved for ten minutes: its worker
 * was stopped, or the queue was emptied (Doc 17 FS-03). It never starts one that nobody approved.
 */
final class ResumeErasuresCommand extends Command
{
    use VisitsActiveTenants;

    private const STUCK = "status IN ('approved', 'running') AND progress_at < now() - interval '10 minutes'";

    protected $signature = 'erasures:resume';

    protected $description = 'Go on with approved erasures that stopped moving (Doc 17)';

    public function handle(): int
    {
        $resumed = 0;
        $failed = $this->visitActiveTenants('Doc 17: companies with an erasure that stopped moving', 'SELECT tenant_id FROM erasure_requests WHERE '.self::STUCK, static function () use (&$resumed): void {
            foreach (DB::table('erasure_requests')->whereRaw(self::STUCK)->pluck('id') as $id) {
                RunErasure::dispatch(app(TenantContext::class)->tenantId(), is_string($id) ? $id : '');
                $resumed++;
            }
        });
        $this->info(sprintf('erasures:resume: %d erasure(s) handed on', $resumed));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
