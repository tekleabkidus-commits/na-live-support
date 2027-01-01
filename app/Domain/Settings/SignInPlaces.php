<?php

declare(strict_types=1);

namespace App\Domain\Settings;

use App\Domain\Auth\Login\IpAllowlist;
use App\Models\Role;
use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * From which addresses the people of a role may sign in (Doc 02 SEC-05, Doc 16 FR-08 "Security").
 * The list belongs to the role, so it is no key of the registry; it stands on the same page and
 * follows the same rules: a version, a second person where the company wants one, an entry in the log.
 *
 * Nobody can shut themselves out: a list for one's own role has to hold the address one is at. And
 * only somebody who may manage roles can write a list, so after every change at least one person who
 * may put it right can still sign in from where they are.
 */
final class SignInPlaces
{
    public const MOST = 50;

    public function __construct(private readonly PendingChanges $pending, private readonly AuditLogger $audit) {}

    /** @return list<array{id: string, name: string, people: int, places: list<string>, version: int}> */
    public function roles(): array
    {
        $people = DB::table('users')->whereNotNull('role_id')->whereNull('disabled_at')->whereNull('service_account_at')->groupBy('role_id')->select('role_id', DB::raw('count(*) as people'))->pluck('people', 'role_id');

        return array_values(Role::query()->whereNull('deleted_at')->orderBy('name')->get()->map(static fn (Role $role): array => [
            'id' => $role->identifier(), 'name' => $role->name, 'people' => is_numeric($people[$role->identifier()] ?? null) ? (int) $people[$role->identifier()] : 0,
            'places' => $role->ip_allowlist ?? [], 'version' => $role->version,
        ])->all());
    }

    /**
     * @param  list<string>  $places  empty: from everywhere
     * @return 'saved'|'same'|'waiting'
     *
     * @throws ChangeRefused
     */
    public function save(Role $role, array $places, int $version, User $by, string $from): string
    {
        $places = array_values(array_unique(array_filter(array_map(trim(...), $places), static fn (string $p): bool => $p !== '')));
        foreach ($places as $place) {
            if (! self::isPlace($place)) {
                throw new ChangeRefused('place_wrong', $place);
            }
        }
        if (count($places) > self::MOST) {
            throw new ChangeRefused('place_many', (string) self::MOST);
        }
        if ($places === ($role->ip_allowlist ?? [])) {
            return 'same';
        }
        if ($places !== [] && $by->role_id === $role->identifier() && ! IpAllowlist::permits($places, $from)) {
            throw new ChangeRefused('place_own', $from);
        }
        if ($role->version !== $version) {
            throw new ChangeRefused('place_changed');
        }
        if ($this->pending->needed()) {
            $this->pending->ask('role.places', ['role' => $role->identifier(), 'places' => $places, 'was' => $role->ip_allowlist ?? []], ['role' => $role->name, 'old' => self::said($role->ip_allowlist ?? []), 'new' => self::said($places)], $by);

            return 'waiting';
        }
        $this->put($role->identifier(), $places, $by, $version);

        return 'saved';
    }

    /**
     * @param  list<string>  $places
     * @param  list<string>|null  $was  the list this change was asked for from
     */
    public function put(string $roleId, array $places, User $by, ?int $version = null, ?array $was = null): void
    {
        DB::transaction(function () use ($roleId, $places, $by, $version, $was): void {
            $role = Role::query()->whereNull('deleted_at')->whereKey($roleId)->lockForUpdate()->first();
            if ($role === null || ($version !== null && $role->version !== $version)) {
                throw new ChangeRefused('place_changed');
            }
            $old = $role->ip_allowlist;
            if ($was !== null && $was !== ($old ?? [])) {
                throw new ChangeRefused('moved', self::said($old ?? []));
            }
            $role->forceFill(['ip_allowlist' => $places === [] ? null : $places, 'version' => $role->version + 1])->save(); // the version is never mass-assigned
            $this->audit->record('rbac.role.updated', 'role', $roleId, AuditActor::Staff, ['old' => ['ip_allowlist' => $old], 'new' => ['ip_allowlist' => $places === [] ? null : $places]], actorId: $by->identifier());
        });
    }

    /** "196.188.1.7", "196.188.0.0/16", and the same in the longer form of addresses. */
    private static function isPlace(string $place): bool
    {
        [$address, $bits] = [...explode('/', $place, 2), null];
        $packed = @inet_pton((string) $address);

        return $packed !== false && ($bits === null || (preg_match('/^\d{1,3}$/', $bits) === 1 && (int) $bits >= 1 && (int) $bits <= strlen($packed) * 8));
    }

    /** @param list<string> $places */
    private static function said(array $places): string
    {
        return $places === [] ? (string) __('settings.places.everywhere') : implode(', ', $places);
    }
}
