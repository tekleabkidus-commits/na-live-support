<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Foundation\Tenancy\TenantState;

/** Doc 01 US-02: the company works again, and what waited goes out. */
final class TenantReactivate extends TenantStateCommand
{
    protected $signature = 'tenant:reactivate
        {company : The short company id (slug) or the company id}
        {--reason= : Why; it is written in the audit trail}
        {--by= : Your name, for the audit trail}';

    protected $description = 'Reactivate a suspended company (Doc 01 FR-05)';

    protected function target(): TenantState
    {
        return TenantState::Active;
    }

    protected function needsTypedName(): bool
    {
        return false;
    }

    /** A company whose setup never finished becomes active through its setup, not here (FS-04). */
    protected function mayStartFrom(TenantState $current): bool
    {
        return $current === TenantState::Suspended;
    }
}
