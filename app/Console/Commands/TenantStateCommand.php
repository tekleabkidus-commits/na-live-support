<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Concerns\NamesCompany;
use App\Domain\Foundation\Tenancy\TenantLifecycle;
use App\Domain\Foundation\Tenancy\TenantState;
use App\Models\Tenant;
use App\Support\Audit\AuditActor;
use App\Support\Settings\SettingsRepository;
use App\Support\Tenancy\RunsWithinTenant;
use Illuminate\Console\Command;

/**
 * The platform owner's state controls (Doc 01 FR-05, US-02, §8) until the platform console
 * has a screen: one command for each way a company's state can go. The change itself, its audit
 * entry and its event are TenantLifecycle's.
 */
abstract class TenantStateCommand extends Command
{
    use NamesCompany;
    use RunsWithinTenant;

    abstract protected function target(): TenantState;

    /** Doc 01 §8: suspend and archive need the company's name typed. */
    abstract protected function needsTypedName(): bool;

    public function handle(TenantLifecycle $lifecycle): int
    {
        $company = $this->company();

        if ($company === null) {
            return self::FAILURE;
        }

        return $this->withinTenant($company->id, function () use ($company, $lifecycle): int {
            $tenant = Tenant::query()->findOrFail($company->id);
            $target = $this->target();
            $words = ['name' => $company->name, 'state' => (string) __('foundation.tenant.state_name.'.$tenant->state()->value)];

            if ($tenant->state() === $target) {
                $this->info($this->copy('already.'.$target->value, $words));

                return self::SUCCESS;
            }

            if (! $tenant->state()->canTransitionTo($target) || ! $this->mayStartFrom($tenant->state())
                || ($target === TenantState::Active && $tenant->getAttribute('provisioned_at') === null)) { // FS-04: never partly active
                $this->error($this->copy('not_from_here', $words));

                return self::FAILURE;
            }

            if ($this->needsTypedName() && ! $this->nameConfirmed($company->name)) {
                return self::FAILURE;
            }

            $reason = $this->reason();

            if ($reason === null) {
                return self::FAILURE;
            }

            $lifecycle->transition($tenant, $target, AuditActor::PlatformAdmin, actorLabel: $this->operator(), reason: $reason);

            $days = app(SettingsRepository::class)->get('tenant.suspended_inbound_retention_days');
            $this->info($this->copy('done.'.$target->value, $words + ['days' => is_int($days) ? (string) $days : '30']));

            return self::SUCCESS;
        });
    }

    /** Narrower than the lifecycle's graph where the graph allows a step that has no use from a console. */
    protected function mayStartFrom(TenantState $current): bool
    {
        return true;
    }
}
