<?php

declare(strict_types=1);

namespace App\Domain\Auth\Password;

use App\Models\User;
use App\Support\Settings\SettingsRepository;
use App\Support\Tenancy\RunsWithinTenant;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

/**
 * Is this person's password older than the company allows (Doc 02 FR-15,
 * `auth.password.max_age_days`, 0 = never expires)?
 *
 * One answer for the two places that need it: the middleware that confines the
 * person, and the Security page that tells them why.
 *
 * Somebody with no `password_changed_at` counts as not expired: the rule is about
 * changes the platform has seen, not a lockout of every older account.
 */
final class PasswordExpiry
{
    use RunsWithinTenant;

    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly TenantContext $context,
    ) {}

    public function hasExpired(User $user, CarbonImmutable $now): bool
    {
        $changedAt = $user->getAttribute('password_changed_at');

        if (! $changedAt instanceof \DateTimeInterface) {
            return false;
        }

        // Web pages bind no tenant, and the setting is the person's own company's.
        $days = $this->withinTenant(
            $user->tenantId(),
            fn (): mixed => $this->settings->get('auth.password.max_age_days'),
            $this->context,
        );
        $days = is_numeric($days) ? (int) $days : 0;

        return $days > 0 && CarbonImmutable::instance($changedAt)->addDays($days)->lessThanOrEqualTo($now);
    }
}
