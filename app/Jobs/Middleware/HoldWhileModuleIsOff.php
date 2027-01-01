<?php

declare(strict_types=1);

namespace App\Jobs\Middleware;

use App\Domain\Modules\ModuleGate;
use App\Domain\Modules\ParkedWork;
use App\Jobs\Modules\ReleaseParkedWork;
use App\Jobs\OutboxConsumer;
use Closure;

/**
 * Doc 16 FR-12 / EC-06: an event for a module that is off waits in `parked_module_work`
 * instead of running. A job already past this point finishes; nothing in flight is cut.
 *
 * The module can come back between the question and the write. So the switch is asked once
 * more after the write, and if it is on, a release is sent for what this job has just put
 * down. `modules:release-parked` finds whatever still slips through, once a minute.
 */
final class HoldWhileModuleIsOff
{
    /** @param Closure(OutboxConsumer): mixed $next */
    public function handle(OutboxConsumer $job, Closure $next): mixed
    {
        $gate = app(ModuleGate::class);
        $key = $gate->holds($job::class, $job->eventId);
        if ($key === null) {
            return $next($job);
        }

        app(ParkedWork::class)->park($key, $job::class, $job->eventId);
        if ($gate->runs($key)) {
            ReleaseParkedWork::dispatch($key);
        }

        return null;
    }
}
