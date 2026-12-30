<?php

declare(strict_types=1);

namespace App\Jobs\Realtime;

use App\Events\Realtime\AccessChanged;
use App\Support\Rbac\CapabilityCacheInvalidator;
use App\Support\Realtime\LiveConnectionNotClosed;
use App\Support\Realtime\LiveConnections;
use App\Support\Tenancy\TenantAware;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Doc 07 SEC-01 / Doc 03 FR-07: a person's rights changed (or their session ended) while
 * their page was open.
 *
 * It runs after the change is committed, and holds the rest of the order: forget the
 * cached rights AGAIN (a request that was reading during the change may have cached the
 * old ones), tell the page to check its rights, then close the connection.
 *
 * Whoever could not be closed is tried again — only they, so nobody is cut twice — and
 * after the last try the job FAILS: it is in failed_jobs and in the log, never silent.
 *
 * `broadcasts` family: this job talks to the WebSocket server, exactly like the pushes
 * there. On any other family a WebSocket outage would hold up unrelated work.
 */
final class CloseLiveConnections implements ShouldQueue
{
    use Queueable, TenantAware;

    /** Seconds to wait before attempt 2, 3, 4 and 5. */
    public const BACKOFF = [1, 5, 20, 60];

    public int $tries = 3;

    /**
     * @param  list<string>  $userIds
     * @param  string|null  $reason  what the page is told on every try: null = "your rights changed",
     *                               AccessChanged::SESSION_ENDED = a session ended and no right changed
     */
    public function __construct(
        public readonly array $userIds,
        public readonly int $attempt = 1,
        public readonly ?string $reason = null,
    ) {
        $this->captureTenant();
        $this->onQueue('broadcasts');
    }

    public function handle(TenantContext $context, CapabilityCacheInvalidator $rights, LiveConnections $live): void
    {
        // isset: a job queued by the version before has no `reason` at all; it means "your rights changed".
        $sessionEnded = isset($this->reason) && $this->reason === AccessChanged::SESSION_ENDED;
        foreach ($this->userIds as $userId) {
            $rights->clear($userId);
            $sessionEnded
                ? $live->sessionEnded($context->tenantId(), $userId)
                : $live->recheck($context->tenantId(), $userId);
        }

        $failed = $live->close($this->userIds);
        if ($failed === []) {
            return;
        }

        $left = array_keys($failed);
        $reason = implode('; ', array_unique($failed));
        $delay = self::BACKOFF[$this->attempt - 1] ?? null;
        if ($delay === null) {
            $live->recordFailure($left, $this->attempt, $reason, final: true);
            $this->fail(LiveConnectionNotClosed::after($this->attempt, $left));

            return;
        }

        $live->recordFailure($left, $this->attempt, $reason, final: false);
        dispatch((new self($left, $this->attempt + 1, $sessionEnded ? AccessChanged::SESSION_ENDED : null))->delay($delay));
    }

    /** A crash of the job itself (not a refused close, which handle() records). */
    public function failed(?Throwable $error): void
    {
        if (! $error instanceof LiveConnectionNotClosed) {
            app(LiveConnections::class)->recordFailure($this->userIds, $this->attempt, $error?->getMessage() ?? 'unknown', final: true);
        }
    }
}
