<?php

declare(strict_types=1);

namespace App\Jobs\Reports;

use App\Domain\Reports\Live\FloorPoke;
use App\Domain\Reports\Live\FloorStore;
use App\Support\Tenancy\TenantAware;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Tells the supervisors' screens of the last change in a busy second (FloorPoke). A lost job costs eight seconds: then every screen asks by itself. */
final class AnnounceFloor implements ShouldQueue
{
    use Queueable, TenantAware;

    public int $tries = 1;

    public function __construct()
    {
        $this->captureTenant();
        $this->onQueue('reports');
    }

    public function handle(FloorStore $store): void
    {
        FloorPoke::announceHeldBack($store);
    }
}
