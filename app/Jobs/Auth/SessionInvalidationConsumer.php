<?php

declare(strict_types=1);

namespace App\Jobs\Auth;

use App\Domain\Foundation\Tenancy\TenantState;
use App\Jobs\OutboxConsumer;
use App\Models\Tenant;
use App\Support\Auth\Sessions\SessionRevoker;
use App\Support\Tenancy\TenantContext;

/**
 * Doc 01 FR-05/EC-03: a company was suspended or archived, so everybody of it is signed out
 * and their live connections end. Every door already refuses them (EnforceTenantState); this
 * is for the pages that are open and only listen.
 *
 * It looks at the company's state NOW, not at the event: a company that was reactivated while
 * this waited in the queue keeps its people signed in.
 */
final class SessionInvalidationConsumer extends OutboxConsumer
{
    protected function queueFamily(): string
    {
        return 'broadcasts';
    }

    public function handle(SessionRevoker $revoker, TenantContext $context): void
    {
        $state = Tenant::query()->findOrFail($context->tenantId())->state();

        if (in_array($state, [TenantState::Suspended, TenantState::Archived], true)) {
            $revoker->revokeEntireTenant($context->tenantId(), 'tenant_'.$state->value);
        }
    }
}
