<?php

declare(strict_types=1);

namespace App\Jobs\Inbox;

use App\Domain\Inbox\Realtime\CountPusher;
use App\Support\Tenancy\TenantAware;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Doc 07 T-03: the view count that the 2-second debounce held back, sent once with the server's count. */
final class PushViewCount implements ShouldQueue
{
    use Queueable, TenantAware;

    public int $tries = 3;

    public function __construct(public readonly string $viewKey)
    {
        $this->captureTenant();
        $this->onQueue('broadcasts');
    }

    public function handle(CountPusher $counts): void
    {
        $counts->pushHeldBack($this->viewKey);
    }
}
