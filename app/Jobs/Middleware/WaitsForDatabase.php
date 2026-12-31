<?php

declare(strict_types=1);

namespace App\Jobs\Middleware;

use App\Support\Database\DatabaseAway;
use App\Support\Queue\DatabaseGate;
use App\Support\Queue\ReturnableJob;
use App\Support\Queue\SafeToRunAgain;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A job in the hand of a worker while the database goes away (ADR 0054). It goes back to its place in the line and
 * uses up no try:
 *   - always, when its own work had not begun (the tenant could not be bound);
 *   - when its work had begun, only a class of SafeToRunAgain, and MOST_CUTS times at most: a job that breaks
 *     the connection by itself then uses its tries like any other and ends where it always ended.
 * A job whose work was FINISHED when the database went (only the company of the session could not be cleared) is
 * done, whatever its class: it does not run again.
 * Every other error is the job's own. The gate keeps the next job in the queue until the database answers.
 *
 * It stands OUTSIDE BindTenantContextToJob; begins() stands inside, right before the job's own work.
 */
final class WaitsForDatabase
{
    public const MOST_CUTS = 5;

    private bool $begun = false;

    private bool $finished = false;

    public function handle(object $job, Closure $next): mixed
    {
        try {
            return $next($job);
        } catch (Throwable $e) {
            if (! DatabaseAway::isBehind($e) || ! $this->givenBack($job, $e)) {
                throw $e;
            }

            return null;
        }
    }

    public function begins(): Closure
    {
        return function (object $job, Closure $next): mixed {
            $this->begun = true;
            $result = $next($job);
            $this->finished = true;

            return $result;
        };
    }

    /** @return bool true: this worker has nothing more to do with the job */
    private function givenBack(object $job, Throwable $e): bool
    {
        $queued = $job->job ?? null;
        if (! $queued instanceof ReturnableJob) {
            return false;
        }

        if ($this->finished) {
            app(DatabaseGate::class)->doubt(); // it also gives the session up, and with it the company
            app(TenantContext::class)->clear();

            return true;
        }

        if ($queued->isDeletedOrReleased()
            || ($this->begun && (! SafeToRunAgain::holds($job::class) || $queued->cuts() >= self::MOST_CUTS))) {
            return false;
        }

        app(DatabaseGate::class)->doubt();

        try {
            $given = $queued->giveBack($this->begun);
            Log::warning('the database is away: the job went back to its place in the line', [
                'metric' => 'queue.job_given_back',
                'job' => $job::class,
                'begun' => $this->begun,
                'was_reserved' => $given,
                'error' => $e::class,
            ]);
        } catch (Throwable $redis) {
            report($redis); // the job is back already, or still reserved: ReturnableJob::giveBack()
        } finally {
            app(TenantContext::class)->clear(); // last: the line above names the company
        }

        return true;
    }
}
