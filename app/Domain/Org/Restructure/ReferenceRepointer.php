<?php

declare(strict_types=1);

namespace App\Domain\Org\Restructure;

use App\Domain\Automation\Engine\RuleCompiler;
use App\Domain\Automation\Rules\RuleTargets;
use App\Domain\Automation\Rules\RuleWriter;
use App\Domain\Sla\Policies\PolicyWriter;
use App\Models\User;
use App\Support\Rbac\CapabilityMapProvider;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Doc 11 FR-18 / R-05, Doc 12's closing rows 9 and 10 — the operator's choice per reference, carried out on the
 * real rows: a rule is pointed at another queue (a new revision, put live) or switched off; an SLA policy of the
 * department follows to the department of the chosen queue. The writers of Doc 12 do it, with their audits.
 *
 * SEC-04: the operator needs the rights these writers ask for. Without them the wizard says so before it starts.
 * A saved view keeps the id it names (FR-18 "references are by id"): nobody rewrites another person's view.
 */
final class ReferenceRepointer
{
    public function __construct(
        private readonly RuleTargets $targets,
        private readonly RuleWriter $rules,
        private readonly RuleCompiler $compiler,
        private readonly PolicyWriter $policies,
        private readonly CapabilityMapProvider $maps,
    ) {}

    /**
     * What this operator may not change, asked before anything is offered.
     *
     * @param  list<array{id: string, name: string}>  $rules
     * @param  list<array{id: string, name: string}>  $policies
     */
    public function blocked(array $rules, array $policies, User $operator): ?string
    {
        $map = $this->maps->mapFor($operator);
        if ($this->real($rules) !== [] && ! ($map->allows('automation.rules.edit') && $map->allows('automation.rules.activate'))) {
            return 'rules_permission_required';
        }

        return $policies !== [] && ! $map->allows('sla.policies.edit') ? 'policies_permission_required' : null;
    }

    /**
     * Every reference has an answer, and every answer names a live queue that is not going away.
     *
     * @param  list<array{id: string, name: string}>  $rules
     * @param  list<array{id: string, name: string}>  $policies
     * @param  array<string, mixed>  $choices
     * @param  list<string>  $going  the queues that are being deleted
     */
    public function assertChoices(array $rules, array $policies, array $choices, array $going, ?string $target, User $operator): void
    {
        $blocked = $this->blocked($rules, $policies, $operator);
        if ($blocked !== null) {
            throw new RestructureRefused($blocked, 'the rules or SLA policies that point here can only be changed by a person who may edit them (SEC-04)');
        }
        foreach ($rules as $rule) {
            $choice = $this->choice($choices['rules'] ?? null, $rule['id']);
            if ($choice['off']) {
                continue;
            }
            if ($choice['to'] === null) {
                throw new RestructureRefused('rule_choice_required', sprintf('rule "%s" points here — choose where it goes (R-05: no silent breakage)', $rule['name']));
            }
            $this->home($choice['to'], $going);
        }
        foreach ($policies as $policy) {
            $choice = $this->choice($choices['sla_policies'] ?? null, $policy['id']);
            if ($choice['off']) {
                continue;
            }
            $to = $choice['to'] ?? $target;
            if ($to === null) {
                throw new RestructureRefused('policy_choice_required', sprintf('SLA policy "%s" is for this department — choose where it goes (R-05: no silent breakage)', $policy['name']));
            }
            $this->home($to, $going);
        }
    }

    /**
     * Before the tickets move, so that nothing new arrives while they do. All of it or none of it.
     *
     * @param  list<array{id: string, name: string}>  $rules
     * @param  list<array{id: string, name: string}>  $policies
     * @param  array<string, mixed>  $choices
     * @param  list<string>  $going
     */
    public function apply(array $rules, array $policies, array $choices, array $going, ?string $departmentId, ?string $target, User $operator): void
    {
        try {
            DB::transaction(fn () => $this->carryOut($rules, $policies, $choices, $going, $departmentId, $target, $operator));
        } catch (InvalidArgumentException $e) {
            throw new RestructureRefused('reference_refused', $e->getMessage());
        }
        // The writers cleared the compiled rules inside the transaction; whoever compiled them meanwhile read the old ones.
        foreach (DB::table('automation_rules')->whereIn('id', array_column($this->real($rules), 'id'))->distinct()->pluck('trigger') as $trigger) {
            if (is_string($trigger)) {
                $this->compiler->invalidate($trigger);
            }
        }
    }

    /**
     * @param  list<array{id: string, name: string}>  $rules
     * @param  list<array{id: string, name: string}>  $policies
     * @param  array<string, mixed>  $choices
     * @param  list<string>  $going
     */
    private function carryOut(array $rules, array $policies, array $choices, array $going, ?string $departmentId, ?string $target, User $operator): void
    {
        foreach ($this->real($rules) as $rule) {
            $choice = $this->choice($choices['rules'] ?? null, $rule['id']);
            $definition = $this->targets->running($rule['id']);
            if ($definition === null) {
                continue;   // switched off since the inventory was read: it sends nothing here any more
            }
            if ($choice['off'] || $choice['to'] === null) {
                $this->rules->deactivate($rule['id'], $operator);

                continue;
            }
            // From the revision that runs: somebody's unfinished draft does not go live by this door.
            $definition['actions'] = $this->repointed((array) ($definition['actions'] ?? []), $going, $departmentId, $choice['to'], $this->home($choice['to'], $going));
            /** @var array{trigger: string, conditions: array<string, mixed>, actions: list<array<string, mixed>>, run_window: ?array<string, mixed>} $definition */
            $this->rules->activate($rule['id'], $this->rules->edit($rule['id'], $definition, $operator), $operator);
        }
        foreach ($policies as $policy) {
            $choice = $this->choice($choices['sla_policies'] ?? null, $policy['id']);
            $to = $choice['to'] ?? $target;
            if ($choice['off'] || $to === null) {
                $this->policies->update($policy['id'], ['active' => false], $operator->identifier());

                continue;
            }
            $match = DB::table('sla_policies')->where('id', $policy['id'])->value('match_conditions');
            /** @var array<string, mixed> $conditions */
            $conditions = is_string($match) ? (array) json_decode($match, true, 16, JSON_THROW_ON_ERROR) : [];
            $this->policies->update($policy['id'], ['match_conditions' => ['department_id' => $this->home($to, $going)] + $conditions], $operator->identifier());
        }
    }

    /**
     * @param  array<array-key, mixed>  $actions
     * @param  list<string>  $going
     * @return list<array<string, mixed>>
     */
    private function repointed(array $actions, array $going, ?string $departmentId, string $queueId, string $home): array
    {
        $out = [];
        foreach ($actions as $action) {
            if (! is_array($action)) {
                continue;
            }
            /** @var array<string, mixed> $action */
            $here = in_array($action['queue_id'] ?? null, $going, true) || ($departmentId !== null && ($action['department_id'] ?? null) === $departmentId);
            if ($here && ($action['type'] ?? null) === 'transfer_department') {
                $action = ['department_id' => $home, 'queue_id' => $queueId] + $action;
            } elseif ($here) {
                $action = ['queue_id' => $queueId] + $action;
            }
            $out[] = $action;
        }

        return $out;
    }

    /** @return array{off: bool, to: ?string} */
    private function choice(mixed $choices, string $id): array
    {
        foreach (is_array($choices) ? $choices : [] as $choice) {
            if (is_array($choice) && ($choice['id'] ?? null) === $id) {
                $to = $choice['new_target_queue_id'] ?? null;

                return ['off' => ($choice['switch_off'] ?? false) === true, 'to' => is_string($to) && $to !== '' ? $to : null];
            }
        }

        return ['off' => false, 'to' => null];
    }

    /**
     * The department of a queue that stays.
     *
     * @param  list<string>  $going
     */
    private function home(string $queueId, array $going): string
    {
        $home = in_array($queueId, $going, true) ? null : DB::table('queues')->where('id', $queueId)->whereNull('deleted_at')->where('is_active', true)->value('department_id');
        if (! is_string($home)) {
            throw new RestructureRefused('target_queue_invalid', 'a rule or policy can only be pointed at a live queue that stays');
        }

        return $home;
    }

    /**
     * The seam rows of the test environments are names in a file: there is nothing to change behind them.
     *
     * @param  list<array{id: string, name: string}>  $rules
     * @return list<array{id: string, name: string}>
     */
    private function real(array $rules): array
    {
        return array_values(array_filter($rules, static fn (array $rule): bool => ! str_starts_with($rule['id'], 'fixture-')));
    }
}
