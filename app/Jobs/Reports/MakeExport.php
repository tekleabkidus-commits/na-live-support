<?php

declare(strict_types=1);

namespace App\Jobs\Reports;

use App\Domain\Reports\Exports\ExportMaker;
use App\Support\Tenancy\TenantAware;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * NFR-05: a file is made in the background. How often it was tried stands in the row, not in the queue: a job that the queue
 * hands out twice finds the row taken and waits.
 */
final class MakeExport implements ShouldQueue
{
    use Queueable, TenantAware;

    public int $tries = 12;

    public int $timeout = 280; // under the five minutes of the "reports" family

    public function __construct(public readonly string $exportId)
    {
        $this->captureTenant();
        $this->onQueue('reports');
    }

    public function handle(ExportMaker $maker): void
    {
        match ($maker->run($this->exportId)) {
            'again' => self::dispatch($this->exportId)->delay(15),
            'busy' => $this->release(120),
            default => null,
        };
    }
}
