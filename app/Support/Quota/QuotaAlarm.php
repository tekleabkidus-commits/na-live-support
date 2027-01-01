<?php

declare(strict_types=1);

namespace App\Support\Quota;

use App\Jobs\Notifications\TellQuota;
use App\Support\Cache\TenantCache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A quota that is used up becomes news at once (Doc 01 NFR-06, Doc 16 FR-08): at most once a day
 * for each quota, because a full one can refuse thousands of requests. The event is written by a
 * job of its own: a refusal takes the transaction around it back, and the news with it. A quota
 * that is nearly used is found by the scheduled quota:thresholds.
 * Nothing that goes wrong here may hold up the work that is being counted.
 */
final class QuotaAlarm
{
    public function __construct(private readonly TenantCache $cache) {}

    public function full(Quota $quota): void
    {
        try {
            if ($this->cache->increment('quota-told:'.$quota->value, 1, 86_400, 'quota.window_expired') === 1) {
                TellQuota::dispatch($quota->value);
            }
        } catch (Throwable $e) {
            Log::warning('the news about a quota could not be passed on', ['quota' => $quota->value, 'exception' => $e::class]);
        }
    }
}
