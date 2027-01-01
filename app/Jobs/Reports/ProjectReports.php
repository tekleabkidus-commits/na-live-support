<?php

declare(strict_types=1);

namespace App\Jobs\Reports;

use App\Domain\Reports\Store\Projector;
use App\Domain\Reports\Store\Touches;
use App\Support\Cache\TenantCache;
use App\Support\Tenancy\TenantAware;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Counts what was touched, a few seconds after the first touch, so a burst of events is one run (NFR-03: an event
 * is in the numbers within a minute; `reports:project` runs every minute for whatever a lost job left).
 */
final class ProjectReports implements ShouldQueue
{
    use Queueable, TenantAware;

    private const WAIT_SECONDS = 5;

    private const MARK = 'reports:projection-planned';

    public int $tries = 1; // the next event, or the next minute, starts the next run

    public function __construct()
    {
        $this->captureTenant();
        $this->onQueue('reports');
    }

    /** One planned run per company: the mark goes when the run begins, so an event during the run plans the next. */
    public static function soon(): void
    {
        if (app(TenantCache::class)->increment(self::MARK, 1, 60, 'reports projection run started') === 1) {
            self::dispatch()->delay(self::WAIT_SECONDS);
        }
    }

    public function handle(Projector $projector, TenantCache $cache, Touches $touches): void
    {
        $cache->forget(self::MARK);
        $projector->drain(45);
        if ($touches->ready() > 0) {
            self::soon();
        }
    }
}
