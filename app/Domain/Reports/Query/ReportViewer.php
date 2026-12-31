<?php

declare(strict_types=1);

namespace App\Domain\Reports\Query;

use App\Domain\Reports\Support\Cast;
use App\Models\Role;
use App\Models\User;
use App\Support\Rbac\CapabilityMapProvider;
use App\Support\Rbac\Scopes\MembershipSource;

/**
 * Who is looking (T-04): the scope of Doc 03 for the module "reports", and the two rights that change a number —
 * people's own figures (BR-04) and responsible-gaming cases (Doc 08 BR-03). Made on the server only, never from input.
 *
 * It can be written down: an export keeps the viewer it was asked with, a schedule the one its owner had at save (FR-17).
 */
final readonly class ReportViewer
{
    /**
     * @param  'Own'|'Team'|'Dept'|'All'|'None'  $scope
     * @param  list<string>  $departmentIds
     * @param  list<string>  $teamIds
     */
    public function __construct(
        public string $userId,
        public string $scope,
        public array $departmentIds,
        public array $teamIds,
        public bool $seesPeople,
        public bool $seesRg,
    ) {}

    public static function of(User $user): self
    {
        $maps = app(CapabilityMapProvider::class);
        $map = $maps->mapFor($user);

        return self::with($user, $map->allows('reports.view') ? ($map->scopeFor('reports') ?? 'None') : 'None', $map->allows('reports.agents.individual'), $maps->verdictFor($user, 'customers.rg_flag.view')->allowed);
    }

    /**
     * FR-15's preview "as role X": that role's scope and rights, with the previewer's own departments and teams — and never
     * a right the previewer does not have, so the preview gives nothing away.
     */
    public static function previewAs(Role $role, User $previewer): self
    {
        $own = self::of($previewer);
        $keys = Cast::strings($role->permissions);
        $scope = in_array('reports.view', $keys, true) ? (Cast::str($role->scopes['reports'] ?? null) ?? 'None') : 'None';
        $order = ['None' => 0, 'Own' => 1, 'Team' => 2, 'Dept' => 3, 'All' => 4];
        if (($order[$scope] ?? 0) > $order[$own->scope]) {
            $scope = $own->scope;
        }

        return self::with($previewer, $scope, $own->seesPeople && in_array('reports.agents.individual', $keys, true), $own->seesRg && in_array('customers.rg_flag.view', $keys, true));
    }

    private static function with(User $user, string $scope, bool $people, bool $rg): self
    {
        $membership = app(MembershipSource::class);
        $scope = in_array($scope, ['Own', 'Team', 'Dept', 'All'], true) ? $scope : 'None';

        return new self($user->identifier(), $scope, match ($scope) {
            'Dept' => $membership->departmentIdsFor($user),
            'Team' => $membership->teamReachDepartmentIdsFor($user),
            default => [],
        }, $scope === 'Team' ? $membership->teamIdsFor($user) : [], $people, $rg);
    }

    /** The same person without people's figures: a wall screen never ranks anybody (US-05, FR-12). */
    public function withoutPeople(): self
    {
        return new self($this->userId, $this->scope, $this->departmentIds, $this->teamIds, false, false);
    }

    public function seesAll(): bool
    {
        return $this->scope === 'All';
    }

    /** With the scope Own every number is one's own: no right over other people's figures is needed for it. */
    public function mayName(?string $agentId): bool
    {
        return $this->seesPeople || ($this->scope === 'Own' && $agentId === $this->userId);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['user_id' => $this->userId, 'scope' => $this->scope, 'department_ids' => $this->departmentIds, 'team_ids' => $this->teamIds, 'people' => $this->seesPeople, 'rg' => $this->seesRg];
    }

    /** @param array<string, mixed> $kept */
    public static function fromArray(array $kept): self
    {
        $scope = Cast::str($kept['scope'] ?? null);

        return new self(
            Cast::str($kept['user_id'] ?? null) ?? '',
            in_array($scope, ['Own', 'Team', 'Dept', 'All'], true) ? $scope : 'None',
            Cast::strings($kept['department_ids'] ?? []),
            Cast::strings($kept['team_ids'] ?? []),
            ($kept['people'] ?? false) === true,
            ($kept['rg'] ?? false) === true,
        );
    }
}
