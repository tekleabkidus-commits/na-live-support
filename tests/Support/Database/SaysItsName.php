<?php

declare(strict_types=1);

namespace Tests\Support\Database;

use App\Support\Tenancy\TenantAware;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/** A tenant job that writes its name and its number of tries behind the name of its company: the order can be read there. */
final class SaysItsName implements ShouldQueue
{
    use Queueable, TenantAware;

    public function __construct(private readonly string $name)
    {
        $this->captureTenant();
    }

    public function handle(): void
    {
        DB::table('tenants')->where('id', $this->tenantId)->update(['name' => DB::raw("name || ' {$this->name}:{$this->job?->attempts()}'")]);
    }
}
