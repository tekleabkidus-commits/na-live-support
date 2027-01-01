<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Foundation\Tenancy\TenantState;

/** Doc 01 FR-05: the end of the contract. Every key is revoked, and there is no way back. */
final class TenantArchive extends TenantStateCommand
{
    protected $signature = 'tenant:archive
        {company : The short company id (slug) or the company id}
        {--reason= : Why; it is written in the audit trail}
        {--confirm-name= : The exact company name, to confirm}
        {--by= : Your name, for the audit trail}';

    protected $description = 'Archive a company for good: all its keys are revoked and it cannot be brought back (Doc 01 FR-05)';

    protected function target(): TenantState
    {
        return TenantState::Archived;
    }

    protected function needsTypedName(): bool
    {
        return true;
    }
}
