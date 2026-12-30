<?php

declare(strict_types=1);

namespace Tests\Support\Database;

use App\Support\Tenancy\TenantAware;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * A tenant job that reads, tells the test, waits until its database is away, and reads again.
 */
final class ReadsWhileTheDatabaseGoesAway implements ShouldQueue
{
    use Queueable, TenantAware;

    public function __construct(private readonly string $marker, private readonly int $port)
    {
        $this->captureTenant();
    }

    public function handle(): void
    {
        file_put_contents($this->marker, implode(',', DB::connection('pgsql')->table('tenants')->pluck('id')->all()));

        // Until nobody listens on the database's port any more (the test takes it away).
        for ($i = 0; $i < 600; $i++) {
            $socket = @fsockopen('127.0.0.1', $this->port, $errno, $error, 0.2);
            if ($socket === false) {
                break;
            }
            fclose($socket);
            usleep(50_000);
        }

        DB::connection('pgsql')->table('tenants')->pluck('id');
    }
}
