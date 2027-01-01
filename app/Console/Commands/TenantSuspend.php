<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Foundation\Tenancy\TenantState;

/** Doc 01 FR-05/US-02: nobody signs in and nothing is sent; what customers write is still kept. */
final class TenantSuspend extends TenantStateCommand
{
    protected $signature = 'tenant:suspend
        {company : The short company id (slug) or the company id}
        {--reason= : Why; it is written in the audit trail}
        {--confirm-name= : The exact company name, to confirm}
        {--by= : Your name, for the audit trail}';

    protected $description = 'Suspend a company: staff are signed out and nothing is sent, incoming messages are kept (Doc 01 FR-05)';

    protected function target(): TenantState
    {
        return TenantState::Suspended;
    }

    /** A company that is still being set up has no staff and no channel: there is nothing to stop (EC-04). */
    protected function mayStartFrom(TenantState $current): bool
    {
        return $current === TenantState::Active;
    }

    protected function needsTypedName(): bool
    {
        return true;
    }
}
