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
    private const ORDER = ['None' => 0, 'Own' => 1, 'Team' => 2, 'Dept' => 3, 'All' => 4];

    /**
     * @param  'Own'|'Team'|'Dept'|'All'|'None'  $scope
     * @param  list<string>  $departmentIds
     * @param  list<string>  $teamIds
     * @param  self|null  $within  a second limit of another kind that must hold as well: a team's work, but only in one department
     */
    public function __construct(
        public string $userId,
        public string $scope,
        public array $departmentIds,
        public array $teamIds,
        public bool $seesPeople,
        public bool $seesRg,
        public ?self $within = null,
    ) {}

    public static function of(User $user): self
    {
        $maps = app(CapabilityMapProvider::class);
        $map = $maps->mapFor($user);

        return self::with($user, $map->allows('reports.view') ? ($map->scopeFor('reports') ?? 'None') : 'None', $map->allows('reports.agents.individual'), $maps->verdictFor($user, 'customers.rg_flag.view')->allowed);
    }

    /**
     * FR-15's preview "as role X": that role's scope and rights, with the previewer's own departments and teams — and never
     * more than the previewer sees, so the preview gives nothing away.
     */
    public static function previewAs(Role $role, User $previewer): self
    {
        $keys = Cast::strings($role->permissions);
        $scope = in_array('reports.view', $keys, true) ? (Cast::str($role->scopes['reports'] ?? null) ?? 'None') : 'None';

        return self::with($previewer, $scope, in_array('reports.agents.individual', $keys, true), in_array('customers.rg_flag.view', $keys, true))->and(self::of($previewer));
    }

    /**
     * What both may see, and nothing else. Two limits of one kind become their common part. Two of different kinds are both
     * kept: a team's people also work in other departments, so "team" is not simply less than "department".
     */
    public function and(self $other): self
    {
        [$low, $high] = self::ORDER[$this->scope] <= self::ORDER[$other->scope] ? [$this, $other] : [$other, $this];
        $people = $this->seesPeople && $other->seesPeople;
        $rg = $this->seesRg && $other->seesRg;
        $alike = $low->scope === $high->scope;
        $departments = $alike ? array_values(array_intersect($low->departmentIds, $high->departmentIds)) : $low->departmentIds;
        $teams = $alike ? array_values(array_intersect($low->teamIds, $high->teamIds)) : $low->teamIds;
        $apart = $alike && (($low->scope === 'Dept' && $departments === []) || ($low->scope === 'Team' && $teams === [])) && ! $low->reachesNothing();
        if ($apart || $low->scope === 'None' || $this->userId !== $other->userId) {
            return new self($this->userId, 'None', [], [], $people, $rg);
        }
        $limits = array_filter([$low->within, $high->within, $alike || $high->scope === 'All' ? null : new self($high->userId, $high->scope, $high->departmentIds, $high->teamIds, $people, $rg)]);
        $within = array_shift($limits);
        foreach ($limits as $limit) {
            $within = $within?->and($limit);
        }

        return $within?->scope === 'None' ? $within : new self($this->userId, $low->scope, $departments, $teams, $people, $rg, $within);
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

    /** No scope at all, or a department or team scope of somebody who is in none. */
    public function reachesNothing(): bool
    {
        return $this->scope === 'None' || ($this->scope === 'Dept' && $this->departmentIds === []) || ($this->scope === 'Team' && $this->teamIds === []);
    }

    /** The same person without people's figures: a wall screen never ranks anybody (US-05, FR-12). */
    public function withoutPeople(): self
    {
        return $this->atMost(people: false, rg: false);
    }

    /** The same person and part of the company, without the names: the file somebody may have after losing that right. */
    public function unnamed(): self
    {
        return $this->atMost(people: false, rg: true);
    }

    /** The same person and part of the company, with no more than these two rights. */
    public function atMost(bool $people, bool $rg): self
    {
        return new self($this->userId, $this->scope, $this->departmentIds, $this->teamIds, $this->seesPeople && $people, $this->seesRg && $rg, $this->within);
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
        return ['user_id' => $this->userId, 'scope' => $this->scope, 'department_ids' => $this->departmentIds, 'team_ids' => $this->teamIds, 'people' => $this->seesPeople, 'rg' => $this->seesRg]
            + ($this->within === null ? [] : ['within' => $this->within->toArray()]);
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
            isset($kept['within']) ? self::fromArray(Cast::map($kept['within'])) : null,
        );
    }
}
