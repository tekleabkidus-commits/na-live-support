<?php

declare(strict_types=1);

namespace Tests\Support\Database;

use App\Support\Tenancy\TenantAware;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Network\DeadLine;

/** A tenant job with one transaction: it writes, and before its next question the line can die. */
final class WritesWhileTheLineDies implements ShouldQueue
{
    use Queueable, TenantAware;

    public function __construct(private readonly string $name, private readonly bool $dies)
    {
        $this->captureTenant();
    }

    public function handle(): void
    {
        DB::transaction(function (): void {
            DB::table('tenants')->update(['name' => DB::raw("name || ' {$this->name}'")]);
            if ($this->dies) {
                DeadLine::say('die');
            }
            DB::table('tenants')->count();
        });
    }
}
