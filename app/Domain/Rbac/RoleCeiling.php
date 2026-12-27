<?php

declare(strict_types=1);

namespace App\Domain\Rbac;

use App\Models\Role;
use App\Models\User;
use App\Support\Rbac\CapabilityMap;
use App\Support\Rbac\CapabilityMapProvider;
use App\Support\Rbac\PermissionCatalog;

/**
 * Nobody hands a person more access than they hold themselves (owner ruling, ADR 0022).
 *
 * "More" has two halves, and both are checked: a permission KEY the actor does not hold,
 * and a wider SCOPE on a key they do hold (a Dept-scoped manager must not create an
 * All-scoped one). The actor side is their EFFECTIVE map (role + overrides), so a deny
 * override lowers the ceiling too.
 *
 * This governs handing a ROLE to a PERSON, and it is always on. Editing what a role
 * contains stays under Doc 03 BR-04's `rbac.strict_grant` setting, unchanged.
 */
final class RoleCeiling
{
    private const SCOPE_RANK = ['Own' => 1, 'Team' => 2, 'Dept' => 3, 'All' => 4];

    public function __construct(
        private readonly CapabilityMapProvider $maps,
        private readonly PermissionCatalog $catalog,
    ) {}

    public function allows(User $actor, Role $role): bool
    {
        return $this->within($this->maps->mapFor($actor), $role);
    }

    /** @throws GrantExceedsActor */
    public function assertAllows(User $actor, Role $role): void
    {
        if (! $this->allows($actor, $role)) {
            throw new GrantExceedsActor($role->name);
        }
    }

    private function within(CapabilityMap $actor, Role $role): bool
    {
        foreach ($role->permissions as $key) {
            if (! $this->catalog->has($key)) {
                continue; // FS-03: an orphan key is never enforced, so it grants nothing
            }
            if (! $actor->allows($key)) {
                return false;
            }

            $definition = $this->catalog->all()[$key];
            if ($definition->scoped
                && $this->rank($role->scopes[$definition->module] ?? null) > $this->rank($actor->scopeFor($definition->module))) {
                return false;
            }
        }

        return true;
    }

    /** An absent scope is the empty set (NFR-04); an unknown word ranks as the widest, so it fails closed. */
    private function rank(?string $scope): int
    {
        return $scope === null ? 0 : (self::SCOPE_RANK[$scope] ?? PHP_INT_MAX);
    }
}
