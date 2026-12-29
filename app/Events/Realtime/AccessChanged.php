<?php

declare(strict_types=1);

namespace App\Events\Realtime;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Doc 07 SEC-01, the second protection (ADR 0033): "your rights changed — drop your
 * channels and ask for them again", on the user's own channel. It says nothing else; the
 * page learns its new rights from the server.
 *
 * `reason: session_ended` = no right changed, one of the person's sessions ended (FR-10's cap, a
 * sign-out elsewhere). All their pages hear it; only the page of THAT session has to stop.
 */
final class AccessChanged implements ShouldBroadcast
{
    use Dispatchable;

    public const NAME = 'access.changed';

    public const SESSION_ENDED = 'session_ended';

    public function __construct(
        public readonly string $tenantId,
        public readonly string $userId,
        public readonly ?string $reason = null,
    ) {}

    public function broadcastOn(): Channel
    {
        return new Channel(sprintf('private-tenant.%s.user.%s', $this->tenantId, $this->userId));
    }

    public function broadcastAs(): string
    {
        return self::NAME;
    }

    /** ADR 0024: the supervised family — `default` has no worker. */
    public function broadcastQueue(): string
    {
        return 'broadcasts';
    }

    /** @return array{v: int, reason?: string} */
    public function broadcastWith(): array
    {
        // isset, not `=== null`: a signal queued by the version before has no `reason` at all, and
        // reading it would fail the job — the page would never hear that its rights changed.
        return ['v' => 1] + (isset($this->reason) ? ['reason' => $this->reason] : []);
    }
}
