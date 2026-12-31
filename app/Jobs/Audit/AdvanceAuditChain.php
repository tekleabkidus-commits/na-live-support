<?php

declare(strict_types=1);

namespace App\Jobs\Audit;

use App\Domain\Audit\Chain\AuditChain;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * One company's lane of the audit chain (Doc 17 T-03): links what waits, seals closed days.
 *
 * It runs with no tenant bound, on the platform connection, because the application role may not
 * write a link (FR-11). Running it twice is harmless: the second run finds the lane taken or
 * nothing to do.
 */
final class AdvanceAuditChain implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1; // the next minute is the retry

    public int $timeout = 240;

    public int $uniqueFor = 300;

    public function __construct(public readonly string $companyId)
    {
        $this->onQueue('audit');
    }

    public function uniqueId(): string
    {
        return $this->companyId;
    }

    public function handle(AuditChain $chain): void
    {
        $chain->advance($this->companyId);
    }
}
