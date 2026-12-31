<?php

declare(strict_types=1);

namespace Tests\Support\Database;

use App\Support\Tenancy\TenantAware;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Network\DeadLine;

/** A tenant job in whose work the database goes away, and stays away until the test says otherwise. */
final class LosesTheDatabase implements ShouldQueue
{
    use Queueable, TenantAware;

    public function __construct()
    {
        $this->captureTenant();
    }

    public function handle(): void
    {
        DeadLine::say('shut');
        DeadLine::say('die');
        DB::table('tenants')->count();
    }
}
