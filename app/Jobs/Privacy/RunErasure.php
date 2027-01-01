<?php

declare(strict_types=1);

namespace App\Jobs\Privacy;

use App\Domain\Privacy\Erasure\ErasureRunner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * One slice of an erasure. It hands itself on until the erasure is finished or has failed;
 * `erasures:resume` picks up one whose job was lost.
 */
final class RunErasure implements ShouldQueue
{
    use Queueable;

    /** Well under the 60 seconds of the queue family, one slow statement included. */
    private const SECONDS = 25.0;

    public int $tries = 3;

    public function __construct(public readonly string $tenantId, public readonly string $requestId)
    {
        $this->onQueue('audit');
    }

    public function handle(ErasureRunner $runner): void
    {
        $wait = $runner->advance($this->tenantId, $this->requestId, self::SECONDS);
        if ($wait !== null) {
            self::dispatch($this->tenantId, $this->requestId)->delay($wait);
        }
    }
}
