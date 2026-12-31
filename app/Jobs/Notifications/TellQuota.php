<?php

declare(strict_types=1);

namespace App\Jobs\Notifications;

use App\Support\Events\EventPublisher;
use App\Support\Tenancy\TenantAware;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/** Writes the event about a full quota (QuotaAlarm says when). Who hears of it is Recipients' question. */
final class TellQuota implements ShouldQueue
{
    use Queueable, TenantAware;

    public int $tries = 3;

    public function __construct(public readonly string $quota)
    {
        $this->captureTenant();
        $this->onQueue('automation');
    }

    public function handle(EventPublisher $events, TenantContext $context): void
    {
        DB::transaction(fn (): string => $events->publish('tenant.quota_exceeded', ['tenant_id' => $context->tenantId(), 'quota' => $this->quota]));
    }
}
