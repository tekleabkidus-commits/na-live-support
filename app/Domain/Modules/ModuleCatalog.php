<?php

declare(strict_types=1);

namespace App\Domain\Modules;

use App\Support\Flags\FeatureRegistry;

/**
 * The switch board's plan, read from registry #7 (Doc 16 FR-11, T-06): which switches are
 * modules, which are parts of one, what needs what. Nothing about a module is written here,
 * so a flag another document registers later is on the board without a change (FR-11).
 */
final class ModuleCatalog
{
    /** @var array<string, array{key: string, label_i18n_key: string, default: bool, tenant_toggleable: bool, owning_doc: string, kind?: string, module?: string, order?: int, requires?: list<string>, channel?: string, customer_channel?: bool, routes?: list<string>, parks?: list<class-string>}> */
    private readonly array $entries;

    public function __construct(FeatureRegistry $registry)
    {
        $entries = [];
        foreach ($registry->all() as $entry) {
            $entries[$entry['key']] = $entry;
        }
        $this->entries = $entries;
    }

    /** @return list<string> module keys in board order */
    public function modules(): array
    {
        $modules = array_filter($this->entries, static fn (array $e): bool => ($e['kind'] ?? null) === 'module');
        uasort($modules, static fn (array $a, array $b): int => [$a['order'] ?? 999, $a['key']] <=> [$b['order'] ?? 999, $b['key']]);

        return array_keys($modules);
    }

    /** @return array{key: string, label_i18n_key: string, default: bool, tenant_toggleable: bool, owning_doc: string, kind?: string, module?: string, order?: int, requires?: list<string>, channel?: string, customer_channel?: bool, routes?: list<string>, parks?: list<class-string>}|null */
    public function entry(string $key): ?array
    {
        return $this->entries[$key] ?? null;
    }

    /** @return list<string> every registered part or stop of this module, plus any flag that names no module at all under "" */
    public function partsOf(string $module): array
    {
        return array_keys(array_filter(
            $this->entries,
            static fn (array $e): bool => ($e['kind'] ?? null) !== 'module' && ($e['module'] ?? '') === $module && ! str_starts_with($e['key'], 'platform.'),
        ));
    }

    /** @return list<string> what this module needs */
    public function requires(string $key): array
    {
        return $this->entries[$key]['requires'] ?? [];
    }

    /** @return list<string> what needs this module, in board order */
    public function dependents(string $key): array
    {
        return array_values(array_filter($this->modules(), fn (string $module): bool => in_array($key, $this->requires($module), true)));
    }

    /** @return list<string> the modules a customer can write in through */
    public function customerChannels(): array
    {
        return array_values(array_filter($this->modules(), fn (string $module): bool => ($this->entries[$module]['customer_channel'] ?? false) === true));
    }

    /**
     * The modules this route belongs to, by its name. A file for an article needs both the
     * Knowledge Base and File Uploads, so a route can have more than one.
     *
     * @return list<string>
     */
    public function modulesOfRoute(string $routeName): array
    {
        return array_keys(array_filter($this->entries, static function (array $entry) use ($routeName): bool {
            foreach ($entry['routes'] ?? [] as $pattern) {
                if (fnmatch($pattern, $routeName, FNM_NOESCAPE)) {
                    return true;
                }
            }

            return false;
        }));
    }

    /**
     * The switches that hold back this durable consumer, each with the position that holds: a
     * module holds while it is off (false), a stop holds while it is on (true).
     *
     * @return array<string, bool>
     */
    public function switchesHolding(string $consumer): array
    {
        $holding = [];
        foreach ($this->entries as $key => $entry) {
            if (in_array($consumer, $entry['parks'] ?? [], true)) {
                $holding[$key] = ($entry['kind'] ?? null) === 'stop';
            }
        }

        return $holding;
    }

    /** The module a conversation of this channel lives in: an adapter's channel name is the entry's `channel`. */
    public function moduleOfChannel(string $channel): ?string
    {
        foreach ($this->entries as $key => $entry) {
            if (($entry['channel'] ?? null) === $channel) {
                return $key;
            }
        }

        return null;
    }
}
