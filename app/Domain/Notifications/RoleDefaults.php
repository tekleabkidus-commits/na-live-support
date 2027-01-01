<?php

declare(strict_types=1);

namespace App\Domain\Notifications;

use App\Domain\Settings\ChangeRefused;
use App\Models\Role;
use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The middle layer (Doc 16 FR-09, EC-04; B6-S12 K05 to K07): what a role gets unless a person chose
 * for themselves, and what nobody of the role can mute. The number of people a change reaches leaves
 * out those who chose: their setting stays, and the page says how many they are.
 */
final class RoleDefaults
{
    public function __construct(private readonly Choices $choices, private readonly AuditLogger $audit, private readonly TenantContext $context) {}

    /** @return list<array{id: string, name: string, people: int}> */
    public function roles(): array
    {
        $people = DB::table('users')->whereNotNull('role_id')->whereNull('disabled_at')->whereNull('service_account_at')->groupBy('role_id')->select(['role_id', DB::raw('count(*) AS people')])->pluck('people', 'role_id');
        $roles = [];
        foreach (Role::query()->whereNull('deleted_at')->orderBy('name')->get() as $role) {
            $count = $people[$role->identifier()] ?? 0;
            $roles[] = ['id' => $role->identifier(), 'name' => (string) $role->name, 'people' => is_numeric($count) ? (int) $count : 0];
        }

        return $roles;
    }

    /** @return array<string, array<string, int>> family => channel => how many people of the role chose for themselves */
    public function chose(string $roleId): array
    {
        $chose = [];
        foreach (DB::table('notification_user_prefs as p')->join('users as u', 'u.id', '=', 'p.user_id')->where('u.role_id', $roleId)->whereNull('u.disabled_at')->whereNotNull('p.is_on')
            ->groupBy('p.family', 'p.channel')->get(['p.family', 'p.channel', DB::raw('count(*) AS people')]) as $row) {
            if (is_string($row->family) && is_string($row->channel) && is_numeric($row->people)) {
                $chose[$row->family][$row->channel] = (int) $row->people;
            }
        }

        return $chose;
    }

    /** @return bool did anything change? */
    public function set(string $roleId, string $family, string $channel, ?bool $on, User $by): bool
    {
        return DB::transaction(function () use ($roleId, $family, $channel, $on, $by): bool {
            $old = $this->choices->role($roleId)[$family][$channel]['on'] ?? null;
            if ($old === $on) {
                return false;
            }
            $this->put($roleId, $family, $channel, ['is_on' => $on, 'updated_by' => $by->identifier()]);
            $this->audit->record('notification.role_default_changed', 'notification_default', $roleId, AuditActor::Staff, [
                'role_id' => $roleId, 'family' => $family, 'channel' => $channel, 'old_value' => $old, 'new_value' => $on,
            ], actorId: $by->identifier());

            return true;
        });
    }

    /** "Cannot be muted", with a name and a reason that everybody who meets the lock can read (BR-06). */
    public function mandate(string $roleId, string $family, string $channel, bool $mandated, string $reason, User $by, ?bool $was = null): bool
    {
        return DB::transaction(function () use ($roleId, $family, $channel, $mandated, $reason, $by, $was): bool {
            $old = $this->choices->role($roleId)[$family][$channel] ?? null;
            if ($was !== null && $was !== ($old['mandated'] ?? false)) {
                throw new ChangeRefused('moved', (string) __('notifications.roles.'.($was ? 'pending_off' : 'pending_on'), ['channel' => __('notifications.channel.'.$channel)]));
            }
            if (($old['mandated'] ?? false) === $mandated && (! $mandated || ($old['reason'] ?? null) === $reason)) {
                return false;
            }
            $this->put($roleId, $family, $channel, [
                'is_mandated' => $mandated, 'mandate_reason' => $mandated ? $reason : null, 'mandated_by' => $mandated ? $by->identifier() : null,
                'mandated_at' => $mandated ? DB::raw('clock_timestamp()') : null, 'updated_by' => $by->identifier(),
            ]);
            $this->audit->record('notification.mandate_changed', 'notification_default', $roleId, AuditActor::Staff, [
                'role_id' => $roleId, 'family' => $family, 'channel' => $channel, 'mandated' => $mandated, 'reason' => $reason,
            ], actorId: $by->identifier());

            return true;
        });
    }

    /** @param array<string, mixed> $values */
    private function put(string $roleId, string $family, string $channel, array $values): void
    {
        DB::table('notification_role_defaults')->upsert(
            [['id' => (string) Str::uuid7(), 'tenant_id' => $this->context->tenantId(), 'role_id' => $roleId, 'family' => $family, 'channel' => $channel] + $values],
            ['tenant_id', 'role_id', 'family', 'channel'], [...array_keys($values), 'updated_at' => DB::raw('clock_timestamp()')],
        );
    }
}
