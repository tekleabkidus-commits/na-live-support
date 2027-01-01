<?php

declare(strict_types=1);

namespace App\Domain\Foundation\Tenancy;

use App\Models\Tenant;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Tenancy\RunsWithinTenant;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Doc 01 FS-03: "enable emergency read-only mode while diagnosing". The flag
 * `platform.emergency_read_only`, read and moved for the company that is bound now.
 *
 * It lives on the company's row and not in a cache or a flag store, because it is for the day
 * when something below those is in doubt (ADR 0089). The platform owner moves it from a console
 * (`tenant:read-only`); no door and no setting of a company can.
 */
final class EmergencyReadOnly
{
    use RunsWithinTenant;

    public const FLAG = 'platform.emergency_read_only';

    public function __construct(
        private readonly TenantContext $context,
        private readonly AuditLogger $audit,
    ) {}

    public function isOn(): bool
    {
        // The whole row, as the door check reads it: a page also opens in the minute before the column is there.
        return Tenant::query()->find($this->context->tenantId())?->getAttribute('read_only_since') !== null;
    }

    public function isOnFor(string $tenantId): bool
    {
        return $this->withinTenant($tenantId, static fn (): bool => app(self::class)->isOn());
    }

    /** @return bool whether anything changed: on twice is once, and the first time stands */
    public function switch(bool $on, string $reason, string $actorLabel): bool
    {
        return DB::transaction(function () use ($on, $reason, $actorLabel): bool {
            $tenant = Tenant::query()->lockForUpdate()->findOrFail($this->context->tenantId());

            if (($tenant->getAttribute('read_only_since') !== null) === $on) {
                return false;
            }

            DB::statement("SELECT set_config('app.read_only_switch', 'on', true)"); // the trigger's permission slip, for this transaction
            Tenant::query()->whereKey($tenant->tenantId())->update(['read_only_since' => $on ? DB::raw('now()') : null]);

            $this->audit->record(
                actionKey: 'tenant.read_only_changed',
                entity: 'tenant',
                entityId: $tenant->tenantId(),
                actorType: AuditActor::PlatformAdmin,
                payload: ['old' => ! $on, 'new' => $on, 'reason' => $reason],
                actorLabel: $actorLabel,
            );

            return true;
        });
    }
}
