<?php

declare(strict_types=1);

namespace App\Jobs\Sms;

use App\Domain\Sms\Pipeline\SendPipeline;
use App\Support\Tenancy\TenantAware;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * The thin queue shell around SendPipeline (T-04: one job per message, on the
 * EVENT's lane queue — the four-supervisor physics keeps a broadcast burst
 * from ever queueing ahead of a resolved-notification). Carries the row id
 * and NOTHING else — no phone, no text, no code rides a queue payload (C-13's
 * spirit; the row is re-read under the job's own tenant context).
 *
 * The job lives as long as its message may wait (`sms.queued_ttl_hours`, EC-12), not for a number of tries: a
 * shaping WAIT and a gateway that is down give the job back again and again, and a count would drop the message
 * of a long broadcast after a minute. The ×4 rounds of a failing SEND live on the row's `attempts`
 * (SendPipeline::RETRY_ROUNDS). An error in our own code is tried `$maxExceptions` times.
 */
final class SendSmsJob implements ShouldQueue
{
    use Queueable, TenantAware;

    public int $maxExceptions = 5;

    /** @var list<int> */
    public array $backoff = [10, 30, 60, 120];

    /** @param  ?int  $retryUntil  the second until which the message may wait */
    public function __construct(public readonly string $smsMessageId, string $lane, public ?int $retryUntil = null)
    {
        $this->retryUntil ??= time() + 24 * 3600;
        $this->captureTenant();
        $this->onQueue($lane);
    }

    public function handle(SendPipeline $pipeline): void
    {
        $delaySeconds = $pipeline->run($this->smsMessageId);
        if ($delaySeconds > 0) {
            $this->release($delaySeconds);
        }
    }
}
