<?php

declare(strict_types=1);

namespace App\Domain\Modules;

use App\Jobs\Modules\ReleaseParkedWork;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Events\EventPublisher;
use App\Support\Flags\FeatureRegistry;
use App\Support\Flags\FlagStoreUnavailable;
use App\Support\Flags\TenantFlagStore;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Laravel\Pennant\Feature;
use Throwable;

/**
 * The one writer of the module switches (Doc 16 FR-12, T-06, SEC-01).
 *
 * A flip is one transaction: the switch itself, everything that moves with it, one audit
 * entry and one event for each. After the commit every copy of the positions is dropped, so
 * the platform follows within the two seconds a process may keep its own (NFR-03).
 *
 * The consequences are not taken from the browser. A person who confirmed "AI Chatbot and AI
 * Copilot go too" confirmed exactly that list; if it changed since, the flip is refused and
 * the new list is shown.
 */
final class ModuleSwitches
{
    /** B6-S13 L08: typed by hand before the last customer channel closes. Not translated: it is a code word (R-11). */
    public const CLOSE_ALL = 'CLOSE ALL';

    public function __construct(
        private readonly ModuleCatalog $catalog,
        private readonly FeatureRegistry $flags,
        private readonly TenantFlagStore $store,
        private readonly TenantContext $context,
        private readonly AuditLogger $audit,
        private readonly EventPublisher $events,
        private readonly ModuleGate $gate,
    ) {}

    /** Is the switch in the position in which work runs? A stop runs work while it is off. */
    public function letsThrough(string $key): bool
    {
        return $this->gate->runs($key);
    }

    /**
     * Who moved each switch last, and when. A switch nobody moved is not in the list.
     *
     * @return array<string, array{is_on: bool, changed_at: string, changed_by: ?string, reason: ?string, cascade_from: ?string}>
     *
     * @throws FlagStoreUnavailable
     */
    public function history(): array
    {
        try {
            $rows = DB::table('tenant_feature_flags as f')->leftJoin('users as u', 'u.id', '=', 'f.changed_by')
                ->get(['f.feature_key', 'f.is_on', DB::raw('f.changed_at::text AS changed_at'), 'u.name', 'f.reason', 'f.cascade_from']);
        } catch (Throwable $e) {
            throw new FlagStoreUnavailable('the module switches cannot be read now', previous: $e);
        }
        $out = [];
        /** @var object{feature_key: string, is_on: bool, changed_at: string, name: ?string, reason: ?string, cascade_from: ?string} $row */
        foreach ($rows as $row) {
            $out[$row->feature_key] = [
                'is_on' => (bool) $row->is_on, 'changed_at' => $row->changed_at, 'changed_by' => $row->name,
                'reason' => $row->reason, 'cascade_from' => $row->cascade_from,
            ];
        }

        return $out;
    }

    public function plan(string $key, bool $on): SwitchPlan
    {
        if (! $on) {
            $also = array_values(array_filter($this->allDependents($key), fn (string $module): bool => $this->flags->active($module)));

            return new SwitchPlan($key, false, $also, [], $this->closesLastChannel($key));
        }

        $history = $this->history();
        $tookDown = array_values(array_filter(
            $this->allDependents($key),
            fn (string $module): bool => ! $this->flags->active($module) && ($history[$module]['cascade_from'] ?? null) === $key,
        ));
        $needs = array_values(array_filter($this->catalog->requires($key), fn (string $module): bool => ! $this->flags->active($module)));

        return new SwitchPlan($key, true, $tookDown, $needs, false);
    }

    /**
     * @param  list<string>  $confirmed  the modules the person was told would move too
     * @param  bool  $alone  switched on without what it once took down: whoever asks has a word of their own about each switch (an import)
     * @param  bool  $runWaiting  false: what waited behind a stop stays in its list for later (B6-S16)
     *
     * @throws SwitchRefused
     * @throws FlagStoreUnavailable
     */
    public function flip(string $key, bool $on, string $actorId, ?string $reason = null, array $confirmed = [], ?string $typed = null, bool $runWaiting = true, bool $alone = false): SwitchPlan
    {
        $entry = $this->catalog->entry($key);
        if ($entry === null) {
            throw new SwitchRefused('unknown_switch');
        }
        if (! $entry['tenant_toggleable']) {
            throw new SwitchRefused('platform_holds_it');
        }

        $tenantId = $this->context->tenantId();
        $plan = $this->agreed($key, $on, $confirmed, $typed, $alone);

        try {
            $plan = DB::transaction(function () use ($key, $on, $actorId, $reason, $confirmed, $typed, $alone, $tenantId): SwitchPlan {
                // One company's flips run one after another. Whoever waited here looks again, at the
                // table and not at a copy: the other person may have moved what this plan rests on.
                DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 16))', ['flags:'.$tenantId]);
                $this->forgetCopies();
                $plan = $this->agreed($key, $on, $confirmed, $typed, $alone);
                foreach ($plan->needs as $module) {
                    $this->move($tenantId, $module, true, $actorId, $reason, null);
                }
                $this->move($tenantId, $key, $on, $actorId, $reason, null);
                foreach ($plan->also as $module) {
                    $this->move($tenantId, $module, $on, $actorId, $reason, $on ? null : $key);
                }

                return $plan;
            });
        } catch (FlagStoreUnavailable|SwitchRefused $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new FlagStoreUnavailable('the flip was not carried out', previous: $e);
        }

        $this->forgetCopies();
        foreach ([$key, ...$plan->also, ...$plan->needs] as $moved) {
            if ($this->letsThrough($moved) && ($runWaiting || ($this->catalog->entry($moved)['kind'] ?? null) !== 'stop')) {
                ReleaseParkedWork::dispatch($moved);
            }
        }

        return $plan;
    }

    /**
     * The plan, if it is the one the person agreed to.
     *
     * @param  list<string>  $confirmed
     *
     * @throws SwitchRefused
     */
    private function agreed(string $key, bool $on, array $confirmed, ?string $typed, bool $alone): SwitchPlan
    {
        $plan = $this->plan($key, $on);
        if ($alone && $on) {
            $plan = new SwitchPlan($key, true, [], $plan->needs, false);
        }
        $moves = [...$plan->also, ...$plan->needs];
        if (array_diff($moves, $confirmed) !== [] || array_diff($confirmed, $moves) !== []) {
            throw new SwitchRefused('confirm_list', $moves);
        }
        if ($plan->closesLastChannel && $typed !== self::CLOSE_ALL) {
            throw new SwitchRefused('confirm_last_channel');
        }

        return $plan;
    }

    private function forgetCopies(): void
    {
        $this->store->forget();
        Feature::flushCache();
    }

    private function move(string $tenantId, string $key, bool $on, string $actorId, ?string $reason, ?string $cascadeFrom): void
    {
        $was = $this->flags->active($key);
        $this->store->write($key, $on, $actorId, $reason, $cascadeFrom);
        if ($was === $on) {
            return; // it stood there already: nothing changed that could be told
        }
        $this->audit->record(
            actionKey: 'features.toggled',
            entity: 'feature_flag',
            entityId: null,
            actorType: AuditActor::Staff,
            payload: ['key' => $key, 'old_value' => $was, 'new_value' => $on, 'reason' => $reason, 'cascade_from' => $cascadeFrom],
            actorId: $actorId,
        );
        $this->events->publish('features.toggled', [
            'tenant_id' => $tenantId, 'feature_key' => $key, 'is_on' => $on, 'cascade_from' => $cascadeFrom, 'actor_id' => $actorId,
        ]);
    }

    /** @return list<string> what stops with it, also at second hand */
    private function allDependents(string $key): array
    {
        $found = [];
        $look = [$key];
        while ($look !== []) {
            foreach ($this->catalog->dependents(array_shift($look)) as $module) {
                if ($module !== $key && ! in_array($module, $found, true)) {
                    $found[] = $module;
                    $look[] = $module;
                }
            }
        }

        return $found;
    }

    private function closesLastChannel(string $key): bool
    {
        $channels = $this->catalog->customerChannels();
        if (! in_array($key, $channels, true) || ! $this->flags->active($key)) {
            return false;
        }

        return array_filter($channels, fn (string $channel): bool => $channel !== $key && $this->flags->active($channel)) === [];
    }
}
