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
 */
final class AccessChanged implements ShouldBroadcast
{
    use Dispatchable;

    public const NAME = 'access.changed';

    public function __construct(public readonly string $tenantId, public readonly string $userId) {}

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

    /** @return array{v: int} */
    public function broadcastWith(): array
    {
        return ['v' => 1];
    }
}
