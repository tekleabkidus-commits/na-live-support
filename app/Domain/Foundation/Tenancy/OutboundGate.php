<?php

declare(strict_types=1);

namespace App\Domain\Foundation\Tenancy;

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * May the company that is bound now send anything out (Doc 01 FR-05)?
 *
 * Asked at the LAST step of every way out (the reply lanes, SMS, automation webhooks, AI),
 * because what was written or started before the suspension is already past every earlier
 * check. The answer is read from the row each time: a cached one would still be sending.
 *
 * Closed means WAIT, never drop: each way out keeps its work and goes on by itself when the
 * company is active again (US-02).
 */
final class OutboundGate
{
    public function __construct(private readonly TenantContext $context) {}

    public function isOpen(): bool
    {
        return $this->state()?->stopsOutboundSends() !== true;
    }

    /** An archived company never comes back, so nobody has to look again at what waits. */
    public function isShutForGood(): bool
    {
        return $this->state() === TenantState::Archived;
    }

    private function state(): ?TenantState
    {
        $state = DB::table('tenants')->where('id', $this->context->tenantId())->value('state');

        return is_string($state) ? TenantState::from($state) : null;
    }
}
