<?php

declare(strict_types=1);

namespace App\Support\Flags;

use App\Support\Tenancy\RunsWithinTenant;
use Laravel\Pennant\Contracts\Driver;

/**
 * Pennant's store over `tenant_feature_flags` (Doc 16 T-06). The scope is the company's id
 * and nothing else: a scope that is no company id answers with the registered default. The
 * row is read and written inside that company (row security), whoever asks.
 *
 * Reading never writes. Pennant's stock store keeps every default it hands out; here a
 * switch nobody moved follows the registry, also when a later release changes its default.
 */
final class TenantFlagDriver implements Driver
{
    use RunsWithinTenant;

    /** @var array<string, callable(mixed): mixed> */
    private array $resolvers = [];

    /** Asked for on every use: this driver outlives the request under Octane, the bound company does not. */
    private function store(): TenantFlagStore
    {
        return app(TenantFlagStore::class);
    }

    public function define(string $feature, callable $resolver): void
    {
        $this->resolvers[$feature] = $resolver;
    }

    /** @return array<int, string> */
    public function defined(): array
    {
        return array_keys($this->resolvers);
    }

    /**
     * @param  array<string, array<int, mixed>>  $features
     * @return array<string, array<int, mixed>>
     */
    public function getAll(array $features): array
    {
        $answers = [];
        foreach ($features as $feature => $scopes) {
            $answers[$feature] = array_map(fn (mixed $scope): mixed => $this->get($feature, $scope), $scopes);
        }

        return $answers;
    }

    public function get(string $feature, mixed $scope): mixed
    {
        $positions = is_string($scope) && $scope !== '' ? $this->withinTenant($scope, fn (): array => $this->store()->positions()) : [];

        return $positions[$feature] ?? (isset($this->resolvers[$feature]) ? ($this->resolvers[$feature])($scope) : false);
    }

    public function set(string $feature, mixed $scope, mixed $value): void
    {
        if (! is_string($scope) || $scope === '') {
            throw new \InvalidArgumentException('a module switch belongs to a company: no company, no write');
        }
        $this->withinTenant($scope, function () use ($feature, $value): void {
            $this->store()->write($feature, $value === true);
            $this->store()->forget();
        });
    }

    public function setForAllScopes(string $feature, mixed $value): void
    {
        throw new \LogicException('one write for every company is not a thing this store does (N-01)');
    }

    public function delete(string $feature, mixed $scope): void
    {
        throw new \LogicException('a switch position is never deleted (Doc 16 BR-04)');
    }

    /** @param array<int, string>|null $features */
    public function purge(?array $features): void
    {
        throw new \LogicException('switch positions are never purged (Doc 16 BR-04)');
    }
}
