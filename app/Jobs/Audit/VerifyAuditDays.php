<?php

declare(strict_types=1);

namespace App\Jobs\Audit;

use App\Domain\Audit\Chain\ChainVerifier;
use App\Domain\Audit\Chain\MismatchAlarm;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** A check that somebody asked for on the screen (Doc 17 FR-13). It has no company bound: the check reads as the platform. */
final class VerifyAuditDays implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 280;

    public function __construct(public readonly string $companyId, public readonly string $from, public readonly string $to)
    {
        $this->onQueue('reports');
    }

    public function handle(ChainVerifier $verifier, MismatchAlarm $alarm): void
    {
        $alarm->raiseIfBroken($verifier->verify($this->companyId, $this->from, $this->to, 'command'));
    }
}
