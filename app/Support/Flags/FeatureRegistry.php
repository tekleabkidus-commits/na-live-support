<?php

declare(strict_types=1);

namespace App\Support\Flags;

use App\Support\Tenancy\TenantContext;
use Laravel\Pennant\Feature;
use RuntimeException;

/**
 * Registry #7 — code-registered feature flags, tenant-scoped through Pennant
 * (Doc 01 FR-11, ADR 0005, N-19).
 *
 * The registry file is the constitution; this class is its reader and enforcement
 * point. Three rules, each load-bearing:
 *
 *   1. NO UNREGISTERED READS. active() on an unknown key throws, the same posture as
 *      the settings engine — a flag that resolves without being registered is a flag
 *      Doc 16 cannot enumerate or toggle (FR-11's whole point).
 *
 *   2. THE SCOPE IS THE TENANT, ALWAYS. Pennant's default scope is the authenticated
 *      user; every resolution here goes through Feature::for(tenantId), so a flag can
 *      never leak a decision from one tenant to another and never depends on who is
 *      logged in. Reading with no tenant bound throws MissingTenantContext.
 *
 *   3. FLAGS HIDE, THEY NEVER DESTROY (N-19). Enforced structurally by the test that
 *      greps every migration for every registered key: a flag may guard rendering and
 *      routing, never schema or deletes.
 *
 * Where the positions are kept: TenantFlagStore, Doc 16's tenant-scoped table under row
 * security. A write goes through App\Domain\Modules\ModuleSwitches, which audits it.
 */
final class FeatureRegistry
{
    /** @var array<string, array{key: string, label_i18n_key: string, default: bool, tenant_toggleable: bool, owning_doc: string, kind?: string, module?: string, order?: int, requires?: list<string>, channel?: string, customer_channel?: bool, routes?: list<string>, parks?: list<class-string>}> */
    private readonly array $entries;

    public function __construct(private readonly TenantContext $context)
    {
        $path = base_path('registries/features.php');

        if (! is_file($path)) {
            throw new RuntimeException('registries/features.php is missing — registry #7 is not optional (ADR 0005).');
        }

        /** @var list<array{key: string, label_i18n_key: string, default: bool, tenant_toggleable: bool, owning_doc: string, kind?: string, module?: string, order?: int, requires?: list<string>, channel?: string, customer_channel?: bool, routes?: list<string>, parks?: list<class-string>}> $raw */
        $raw = require $path;

        $entries = [];
        foreach ($raw as $entry) {
            $entries[$entry['key']] = $entry;
        }

        $this->entries = $entries;
    }

    /**
     * Register every flag with Pennant. Called once at boot; the closure yields the
     * registered default for any scope that has no explicit decision stored.
     */
    public function defineAll(): void
    {
        foreach ($this->entries as $key => $entry) {
            Feature::define($key, static fn (mixed $scope): bool => $entry['default']);
        }
    }

    /**
     * The enumeration Doc 16 renders (FR-11): every flag, its label key, its default,
     * and whether an operator may touch it.
     *
     * @return list<array{key: string, label_i18n_key: string, default: bool, tenant_toggleable: bool, owning_doc: string, kind?: string, module?: string, order?: int, requires?: list<string>, channel?: string, customer_channel?: bool, routes?: list<string>, parks?: list<class-string>}>
     */
    public function all(): array
    {
        return array_values($this->entries);
    }

    public function isRegistered(string $key): bool
    {
        return isset($this->entries[$key]);
    }

    /**
     * Resolve a flag for the BOUND tenant. A part is only on while its module is on (Doc 16
     * FR-12): switching Voice off takes every recording button with it, and each one stands
     * where it stood when the module comes back (BR-04).
     */
    public function active(string $key): bool
    {
        if (! $this->isRegistered($key)) {
            throw UnregisteredFeature::forKey($key);
        }

        $entry = $this->entries[$key];
        if (($entry['kind'] ?? null) === 'part' && isset($entry['module']) && ! $this->active($entry['module'])) {
            return false;
        }

        return (bool) Feature::for($this->context->tenantId())->active($key);
    }
}
