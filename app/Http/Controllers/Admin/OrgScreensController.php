<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Org\Membership\DepartmentAccess;
use App\Domain\Org\Membership\EffectiveMembers;
use App\Domain\Org\OrgRefused;
use App\Domain\Org\Restructure\ReferenceInventory;
use App\Domain\Org\Structure\DepartmentWriter;
use App\Domain\Org\Structure\QueueWriter;
use App\Domain\Org\Structure\TeamWriter;
use App\Domain\Routing\Estimator\EstimateEndpoint;
use App\Domain\Routing\Hours\HoursContract;
use App\Domain\Routing\Priority\StarvationCap;
use App\Domain\Routing\Supervision\StrategyPreview;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Database\OwnRow;
use App\Support\Problem\ErrorCode;
use App\Support\Problem\ProblemDetails;
use App\Support\Rbac\CapabilityMapProvider;
use App\Support\Problem\RefusalText;
use App\Support\Rbac\PageCapabilities;
use App\Support\Settings\SettingsRepository;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Doc 11 §8/§9/§13 — Backoffice → Organization (S11 step 12; FULL fidelity to B5-S09
 * J01–J15; R-D11-3). The screen is a PREVIEW of what will actually happen, not a form of
 * settings: the RR panel shows the real rotation (the strategy's own order), load rows the
 * real counters, the skill panel the real matchers and the live hold state, J14 the
 * breakdown behind "0 eligible", J15 the bands as the customer reads them (SEC-05's own
 * fence quoted in the drawing). Every mutation goes through the step-3b writers (their
 * audits and refusals); J20's edit conflict is a compare-and-refuse on `updated_at` —
 * nothing is overwritten silently, the operator chooses (Reload theirs / Keep mine).
 */
final class OrgScreensController extends Controller
{
    public function __construct(
        private readonly PageCapabilities $capabilities,
        private readonly EffectiveMembers $members,
        private readonly StrategyPreview $preview,
        private readonly HoursContract $hours,
        private readonly CapabilityMapProvider $maps,
    ) {}

    public function show(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        return Inertia::render('Admin/Org/Organization', [
            'can' => $this->capabilities->for($user, 'Admin/Org/Organization'),
            'copy' => __('org'),
            'departments' => $this->departments(),
            'teams' => $this->teams(),
            'queues' => $this->queues(),
            'staff' => $this->addableStaff(),
            'brokenRules' => $this->brokenRules(),
            'starvationMinutes' => app(SettingsRepository::class)->get(StarvationCap::SETTING),
            'capacityDefault' => app(SettingsRepository::class)->get('routing.capacity.default'),
        ]);
    }

    /**
     * FR-04 / §8 "rule-target orphans" (B5-J06): running rules that name a queue which is gone. Their tickets fall to
     * the department default, and nobody would see why.
     *
     * @return list<array{id: string, name: string}>
     */
    private function brokenRules(): array
    {
        /** @var list<object{id: string, name: string}> $rows */
        $rows = DB::select(
            "SELECT DISTINCT r.id, r.name FROM automation_rules r JOIN automation_rule_revisions v ON v.id = r.active_revision_id
               CROSS JOIN LATERAL jsonb_array_elements(v.definition->'actions') a
              WHERE r.active AND a->>'queue_id' IS NOT NULL
                AND NOT EXISTS (SELECT 1 FROM queues q WHERE q.id::text = a->>'queue_id' AND q.deleted_at IS NULL)
              ORDER BY r.name, r.id",
        );

        return array_map(static fn (object $row): array => ['id' => $row->id, 'name' => $row->name], $rows);
    }

    /**
     * The name of a department in the language of the person who reads it (§14: structure names are operator content).
     *
     * @param  array<string, string>  $name
     */
    private function said(array $name, string $else): string
    {
        return $name[app()->getLocale()] ?? $name['en'] ?? $else;
    }

    /**
     * Who can be added to a department or queue: every person who is not disabled. An
     * invited person counts, so an admin can place a new agent before their first login.
     *
     * @return list<array{id: string, name: string, email: string}>
     */
    private function addableStaff(): array
    {
        /** @var list<object{id: string, name: string, email: string}> $rows */
        $rows = DB::table('users')->whereNull('disabled_at')->whereNull('service_account_at')
            ->orderBy('name')->orderBy('id')->get(['id', 'name', 'email'])->all();

        return array_map(static fn (object $row): array => ['id' => $row->id, 'name' => $row->name, 'email' => $row->email], $rows);
    }

    /** @return array<string, list<array{id: string, name: string}>> department id → people given access to it directly */
    private function departmentPeople(): array
    {
        /** @var list<object{department_id: string, id: string, name: string}> $rows */
        $rows = DB::table('user_departments as ud')->join('users as u', 'u.id', '=', 'ud.user_id')
            ->whereNull('ud.ended_at')->whereNull('u.disabled_at')->orderBy('u.name')
            ->get(['ud.department_id', 'u.id', 'u.name'])->all();
        $people = [];
        foreach ($rows as $row) {
            $people[$row->department_id][] = ['id' => $row->id, 'name' => $row->name];
        }

        return $people;
    }

    /** @return list<array<string, mixed>> */
    private function departments(): array
    {
        /** @var list<object{id: string, name: string, slug: string, description: ?string, position: int|string, default_queue_id: ?string, business_hours_override_ref: ?string, is_active: bool, updated_at: ?string}> $rows */
        $rows = DB::table('departments')->whereNull('deleted_at')->orderBy('position')->orderBy('slug')
            ->get(['id', 'name', 'slug', 'description', 'position', 'default_queue_id', 'business_hours_override_ref', 'is_active', 'updated_at'])->all();
        $queueCounts = DB::table('queues')->whereNull('deleted_at')->selectRaw('department_id, count(*) AS n')->groupBy('department_id')->pluck('n', 'department_id');
        $queueNames = DB::table('queues')->whereNull('deleted_at')->pluck('name', 'id');
        $ownHours = DB::table('business_calendars')->whereNotNull('department_id')->where('active', true)->pluck('id', 'department_id');
        $people = $this->departmentPeople();

        return array_map(function (object $row) use ($queueCounts, $queueNames, $ownHours, $people): array {
            /** @var array<string, string> $name */
            $name = (array) json_decode($row->name, true);

            return [
                'id' => $row->id,
                'name' => $name,
                'label' => $this->said($name, $row->slug),
                'slug' => $row->slug,
                'description' => is_string($row->description) ? ((array) json_decode($row->description, true))['en'] ?? null : null,
                'position' => (int) $row->position,
                'default_queue_id' => $row->default_queue_id,
                'default_queue_name' => $row->default_queue_id !== null ? ($queueNames[$row->default_queue_id] ?? null) : null,
                'business_hours_override_ref' => $row->business_hours_override_ref,
                'hours' => ['own' => isset($ownHours[$row->id])] + array_diff_key($this->hours->windowFor($row->id), ['days' => 0]),
                'is_active' => (bool) $row->is_active,
                'queue_count' => is_numeric($queueCounts[$row->id] ?? null) ? (int) $queueCounts[$row->id] : 0,
                'updated_at' => $row->updated_at,
                'people' => $people[$row->id] ?? [],
            ];
        }, $rows);
    }

    /** @return list<array<string, mixed>> */
    private function teams(): array
    {
        /** @var list<object{id: string, name: string, description: ?string}> $teams */
        $teams = DB::table('teams')->whereNull('deleted_at')->orderBy('name')->get(['id', 'name', 'description'])->all();
        $memberOf = [];
        /** @var list<object{user_id: string, name: string}> $everyone */
        $everyone = DB::table('team_members as tm')->join('teams as t', 't.id', '=', 'tm.team_id')->whereNull('t.deleted_at')->orderBy('t.name')->get(['tm.user_id', 't.name'])->all();
        foreach ($everyone as $row) {
            $memberOf[$row->user_id][] = $row->name;
        }
        $out = [];
        foreach ($teams as $team) {
            /** @var list<object{user_id: string, is_lead: bool, name: string}> $members */
            $members = DB::table('team_members as tm')->join('users as u', 'u.id', '=', 'tm.user_id')
                ->where('tm.team_id', $team->id)->orderBy('u.name')->get(['tm.user_id', 'tm.is_lead', 'u.name'])->all();
            // The departments this team SERVES (via its queues) and, per member, whether they can see each.
            /** @var list<object{department_id: string, department_name: string}> $served */
            $served = DB::table('queue_teams as qt')->join('queues as q', 'q.id', '=', 'qt.queue_id')->join('departments as d', 'd.id', '=', 'q.department_id')
                ->whereNull('q.deleted_at')->whereNull('d.deleted_at')->where('qt.team_id', $team->id)
                ->distinct()->orderBy('d.name')->get(['q.department_id', 'd.name as department_name'])->all();
            $memberRows = [];
            foreach ($members as $member) {
                $memberUser = User::query()->with('role')->find($member->user_id);
                $chips = [];
                $warnings = [];
                foreach ($served as $dept) {
                    /** @var array<string, string> $deptName */
                    $deptName = (array) json_decode($dept->department_name, true);
                    $label = $this->said($deptName, $dept->department_id);
                    if ($memberUser instanceof User && $this->members->reaches($memberUser, $dept->department_id)) {
                        $chips[] = ['department_id' => $dept->department_id, 'department' => $label];
                    } else {
                        // J06: the warning names the SPECIFIC misconfiguration (FR-04's badge, drawn).
                        $warnings[] = ['department_id' => $dept->department_id, 'department' => $label];
                    }
                }
                $memberRows[] = ['user_id' => $member->user_id, 'name' => $member->name, 'is_lead' => (bool) $member->is_lead, 'chips' => $chips, 'warnings' => $warnings,
                    'role' => $memberUser?->role?->getAttribute('name'),
                    'everywhere' => $memberUser instanceof User && $this->maps->mapFor($memberUser)->scopeFor('tickets') === 'All',
                    'also_in' => array_values(array_diff($memberOf[$member->user_id] ?? [], [$team->name]))];
            }
            $out[] = ['id' => $team->id, 'name' => $team->name, 'description' => $team->description, 'members' => $memberRows,
                'served_departments' => array_map(function (object $d): array {
                    /** @var array<string, string> $n */
                    $n = (array) json_decode($d->department_name, true);

                    return ['id' => $d->department_id, 'name' => $this->said($n, $d->department_id)];
                }, $served)];
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function queues(): array
    {
        /** @var list<object{id: string, department_id: string, name: string, position: int|string, assignment_strategy: string, capacity_per_agent: ?int, priority_rules: string, skill_matchers: string, skill_fallback: string, routing_tags: string, is_rg: bool, is_active: bool, updated_at: ?string}> $rows */
        $rows = DB::table('queues')->whereNull('deleted_at')->orderBy('position')->orderBy('name')
            ->get(['id', 'department_id', 'name', 'position', 'assignment_strategy', 'capacity_per_agent', 'priority_rules', 'skill_matchers', 'skill_fallback', 'is_rg', 'is_active', 'updated_at', DB::raw('to_json(routing_tags)::text AS routing_tags')])->all();
        $estimate = app(EstimateEndpoint::class);
        $teamNames = DB::table('teams')->whereNull('deleted_at')->pluck('name', 'id');
        /** @var array<string, list<string>> $teamsOf */
        $teamsOf = DB::table('queue_teams')->get(['queue_id', 'team_id'])->groupBy('queue_id')->map(static fn ($links) => $links->pluck('team_id')->all())->all();
        $open = app(ReferenceInventory::class)->openByQueue();
        $out = [];
        foreach ($rows as $row) {
            $members = $this->members->members($row->id);
            $names = [];
            $ids = array_column($members, 'user_id');
            if ($ids !== []) {
                /** @var array<string, string> $names */
                $names = DB::table('users')->whereIn('id', $ids)->pluck('name', 'id')->all();
            }
            $memberRows = array_map(static fn (array $m): array => $m + ['name' => $names[$m['user_id']] ?? $m['user_id'], 'team_name' => $m['team_id'] === null ? null : ($teamNames[$m['team_id']] ?? null)], $members);
            /** @var list<mixed> $matchers */
            $matchers = (array) json_decode($row->skill_matchers, true);
            $preview = $this->preview->of($row->id, $row->assignment_strategy);
            $missing = $row->assignment_strategy === 'skill_based' ? $this->preview->missingLanguages($row->id, $matchers, $preview['free']) : [];
            $hours = $this->hours->windowFor($row->department_id);
            $waiting = app(\App\Domain\Routing\Waiting\WaitingSets::class)->depth($row->id);
            $out[] = [
                'id' => $row->id,
                'department_id' => $row->department_id,
                'name' => $row->name,
                'strategy' => $row->assignment_strategy,
                'capacity_per_agent' => $row->capacity_per_agent,
                'boosts' => (array) json_decode($row->priority_rules, true),
                'skill_matchers' => $matchers,
                'skill_fallback' => $row->skill_fallback,
                'routing_tags' => (array) json_decode($row->routing_tags, true),
                'is_rg' => (bool) $row->is_rg,
                'is_active' => (bool) $row->is_active,
                'updated_at' => $row->updated_at,
                'members' => $memberRows,
                'team_ids' => $teamsOf[$row->id] ?? [],
                'open_tickets' => $open[$row->id] ?? 0,
                'lines' => array_map(static fn (array $line): array => $line + ['name' => $names[$line['user_id']] ?? $line['user_id']], $preview['lines']),
                'tie' => $preview['tie'],
                'missing' => array_map(static fn (array $one): array => ['language' => (string) __('ref.language.'.$one['language']), 'waiting' => $one['waiting']], $missing),
                'breakdown' => ['members' => count($memberRows), 'online' => $preview['online'], 'at_capacity' => $preview['at_capacity'], 'free' => count($preview['free']), 'waiting' => $waiting],
                'opens_at' => $hours['open'] === '00:00' && $hours['close'] === '24:00' ? null : $hours['open'],
                'estimate' => $estimate->forQueue($row->id),
                'rules_targeting' => app(QueueWriter::class)->rulesTargeting($row->id),
            ];
        }

        return $out;
    }

    /**
     * C-04: a wrong field is a 422 with its name. Left to the framework it is a redirect, and the page would follow it and
     * say "saved".
     *
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private function checked(Request $request, array $rules): array
    {
        try {
            /** @var array<string, mixed> $input */
            $input = $request->validate($rules);

            return $input;
        } catch (ValidationException $e) {
            /** @var array<string, list<string>> $errors */
            $errors = $e->errors();
            throw new HttpResponseException(ProblemDetails::response(ErrorCode::ValidationFailed, 422, 'invalid input', errors: $errors));
        }
    }

    /** J20: the compare-and-refuse — the operator's choice, never a silent overwrite. */
    private function conflictGuard(string $table, string $id, Request $request): ?JsonResponse
    {
        $expected = $request->input('expected_updated_at');
        if (! is_string($expected) || $expected === '') {
            return null;   // "Keep mine and save" resubmits WITHOUT the guard — deliberate, drawn.
        }
        $current = DB::table($table)->where('id', $id)->value('updated_at');
        // A row nobody has changed yet has no stamp: "never" says that this is what the person saw.
        if ((is_string($current) ? $current : 'never') !== $expected) {
            return ProblemDetails::response(ErrorCode::RoutingRefused, 409, 'edited by someone else', extra: ['refusal_code' => 'edit_conflict', 'their_updated_at' => $current]);
        }

        return null;
    }

    /**
     * Doc 11 FR-18 (S11 step 13) — the delete-wizard PAGE (B5-S10 J16/J19). The page carries only
     * the target's identity; the inventory, choices, confirmation and progress all come from the
     * step-10 JSON doors (ONE truth — the wizard renders what the door answers).
     */
    public function queueWizard(Request $request, string $queueId): Response
    {
        /** @var object{id: string, name: string, department_id: string, is_rg: bool}|null $queue */
        $queue = DB::table('queues')->where('id', $queueId)->whereNull('deleted_at')->first(['id', 'name', 'department_id', 'is_rg']);
        abort_if($queue === null, 404);
        /** @var User $user */
        $user = $request->user();

        return Inertia::render('Admin/Org/RestructureWizard', [
            'can' => $this->capabilities->for($user, 'Admin/Org/RestructureWizard'),
            'copy' => __('org'),
            'kind' => 'queue',
            'target' => ['id' => $queue->id, 'name' => $queue->name, 'department_id' => $queue->department_id, 'is_rg' => (bool) $queue->is_rg],
            'targets' => $this->moveTargets($queue->id, null),
        ]);
    }

    /** J18: the department wizard page (RG replacement handled by the door's own refusal). */
    public function departmentWizard(Request $request, string $departmentId): Response
    {
        /** @var object{id: string, name: string}|null $department */
        $department = DB::table('departments')->where('id', $departmentId)->whereNull('deleted_at')->first(['id', 'name']);
        abort_if($department === null, 404);
        /** @var array<string, string> $name */
        $name = (array) json_decode($department->name, true);
        /** @var User $user */
        $user = $request->user();

        return Inertia::render('Admin/Org/RestructureWizard', [
            'can' => $this->capabilities->for($user, 'Admin/Org/RestructureWizard'),
            'copy' => __('org'),
            'kind' => 'department',
            'target' => ['id' => $department->id, 'name' => $this->said($name, $department->id)],
            'targets' => $this->moveTargets(null, $department->id),
        ]);
    }

    /**
     * J17's reversible door (step 13): deactivate stops intake, keeps every ticket. The writer
     * audits (org.queue.deactivated) and returns the [D12] rules now falling to the default.
     */
    public function deactivateQueue(Request $request, string $queueId): JsonResponse
    {
        OwnRow::orNotFound('queues', $queueId);
        /** @var User $user */
        $user = $request->user();
        try {
            $falling = app(QueueWriter::class)->deactivate($queueId, $user->identifier());
        } catch (OrgRefused $e) {
            return ProblemDetails::response(ErrorCode::RoutingRefused, 422, $e->getMessage(), extra: ['refusal_code' => $e->refusalCode]);
        }

        return new JsonResponse(['ok' => true, 'rules_falling_to_default' => $falling]);
    }

    /**
     * The step-2 choice dropdowns\' candidates: every LIVE, ACTIVE queue except the target itself /
     * the department being deleted (the door re-validates — this list is a convenience, not a law).
     *
     * @return list<array{id: string, name: string, department_id: string, department: string}>
     */
    private function moveTargets(?string $excludeQueueId, ?string $excludeDepartmentId): array
    {
        /** @var array<string, string> $departments */
        $departments = DB::table('departments')->whereNull('deleted_at')->pluck('name', 'id')->all();
        /** @var list<object{id: string, name: string, department_id: string}> $rows */
        $rows = DB::table('queues')->whereNull('deleted_at')->where('is_active', true)
            ->when($excludeQueueId !== null, fn ($q) => $q->where('id', '!=', $excludeQueueId))
            ->when($excludeDepartmentId !== null, fn ($q) => $q->where('department_id', '!=', $excludeDepartmentId))
            ->orderBy('name')->get(['id', 'name', 'department_id'])->all();

        return array_map(function (object $row) use ($departments): array {
            /** @var array<string, string> $deptName */
            $deptName = (array) json_decode($departments[$row->department_id] ?? '{}', true);

            return ['id' => $row->id, 'name' => $row->name, 'department_id' => $row->department_id, 'department' => $this->said($deptName, '')];
        }, $rows);
    }

    public function updateDepartment(Request $request, string $departmentId): JsonResponse
    {
        OwnRow::orNotFound('departments', $departmentId);
        /** @var array<string, mixed> $input */
        $input = $this->checked($request, [
            'name' => ['sometimes', 'array'], 'name.*' => ['string', 'max:120'], 'slug' => ['sometimes', 'string', 'max:60', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/'], 'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'default_queue_id' => ['sometimes', 'string', 'uuid'], 'business_hours_override_ref' => ['sometimes', 'nullable', 'string', 'max:120'],
            'is_active' => ['sometimes', 'boolean'], 'expected_updated_at' => ['nullable', 'string'],
        ]);
        if (($conflict = $this->conflictGuard('departments', $departmentId, $request)) !== null) {
            return $conflict;
        }
        /** @var User $user */
        $user = $request->user();
        try {
            app(DepartmentWriter::class)->update($departmentId, array_diff_key($input, ['expected_updated_at' => 0]), $user->identifier());
        } catch (OrgRefused $e) {
            return ProblemDetails::response(ErrorCode::RoutingRefused, 422, $e->getMessage(), extra: ['refusal_code' => $e->refusalCode]);
        }

        return new JsonResponse(['ok' => true, 'updated_at' => DB::table('departments')->where('id', $departmentId)->value('updated_at')]);
    }

    public function reorderDepartment(Request $request, string $departmentId): JsonResponse
    {
        OwnRow::orNotFound('departments', $departmentId);
        /** @var array{position: int} $input */
        $input = $this->checked($request, ['position' => ['required', 'integer', 'min:0', 'max:1000']]);
        /** @var User $user */
        $user = $request->user();
        try {
            app(DepartmentWriter::class)->reorder($departmentId, $input['position'], $user->identifier());
        } catch (OrgRefused $e) {
            return ProblemDetails::response(ErrorCode::RoutingRefused, 422, $e->getMessage(), extra: ['refusal_code' => $e->refusalCode]);
        }

        return new JsonResponse(['ok' => true]);
    }

    public function updateQueue(Request $request, string $queueId): JsonResponse
    {
        OwnRow::orNotFound('queues', $queueId);
        /** @var array<string, mixed> $input */
        $input = $this->checked($request, [
            'name' => ['sometimes', 'string', 'max:120'], 'assignment_strategy' => ['sometimes', 'string'],
            'capacity_per_agent' => ['sometimes', 'nullable', 'integer'], 'priority_rules' => ['sometimes', 'array'],
            'skill_matchers' => ['sometimes', 'array'], 'skill_fallback' => ['sometimes', 'string'],
            'routing_tags' => ['sometimes', 'array', 'max:50'], 'routing_tags.*' => ['string', 'max:60'], 'position' => ['sometimes', 'integer', 'min:0', 'max:1000'], 'is_active' => ['sometimes', 'boolean'],
            'expected_updated_at' => ['nullable', 'string'],
        ]);
        if (($conflict = $this->conflictGuard('queues', $queueId, $request)) !== null) {
            return $conflict;
        }
        /** @var User $user */
        $user = $request->user();
        try {
            $result = app(QueueWriter::class)->update($queueId, array_diff_key($input, ['expected_updated_at' => 0]), $user->identifier());
        } catch (OrgRefused $e) {
            return ProblemDetails::response(ErrorCode::RoutingRefused, 422, $e->getMessage(), extra: ['refusal_code' => $e->refusalCode]);
        }

        return new JsonResponse(['ok' => true, 'warnings' => $result, 'updated_at' => DB::table('queues')->where('id', $queueId)->value('updated_at')]);
    }

    public function createQueue(Request $request): JsonResponse
    {
        /** @var array{department_id: string, name: string, assignment_strategy?: string} $input */
        $input = $this->checked($request, ['department_id' => ['required', 'string', 'uuid'], 'name' => ['required', 'string', 'max:120'], 'assignment_strategy' => ['sometimes', 'string']]);
        /** @var User $user */
        $user = $request->user();
        try {
            $id = app(QueueWriter::class)->create($input['department_id'], $input['name'], $user->identifier(), $input['assignment_strategy'] ?? 'round_robin');
        } catch (OrgRefused $e) {
            return ProblemDetails::response(ErrorCode::RoutingRefused, 422, $e->getMessage(), extra: ['refusal_code' => $e->refusalCode]);
        }

        return new JsonResponse(['ok' => true, 'id' => $id], 201);
    }

    /** FR-01 / BR-04: a department is made with its first queue in one step, so there is never one without a default. */
    public function createDepartment(Request $request): JsonResponse
    {
        /** @var array{name: array<string, string|null>, slug?: string|null, description?: string|null} $input */
        $input = $this->checked($request, ['name' => ['required', 'array:en,am'], 'name.en' => ['required', 'string', 'max:120'], 'name.am' => ['nullable', 'string', 'max:120'],
            'slug' => ['nullable', 'string', 'max:60', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/'], 'description' => ['nullable', 'string', 'max:500']]);
        $name = array_filter($input['name'], static fn (?string $text): bool => $text !== null && trim($text) !== '');
        $slug = $input['slug'] ?? null;

        return $this->made(fn (string $actor): string => app(DepartmentWriter::class)->create($name, $slug ?? DepartmentWriter::slugFor($name['en'] ?? ''), $actor, $input['description'] ?? null)['department_id'], $request);
    }

    public function createTeam(Request $request): JsonResponse
    {
        /** @var array{name: string, description?: string|null} $input */
        $input = $this->checked($request, ['name' => ['required', 'string', 'max:120'], 'description' => ['nullable', 'string', 'max:500']]);

        return $this->made(fn (string $actor): string => app(TeamWriter::class)->create($input['name'], $actor, $input['description'] ?? null), $request);
    }

    public function updateTeam(Request $request, string $teamId): JsonResponse
    {
        OwnRow::orNotFound('teams', $teamId);
        /** @var array{name: string} $input */
        $input = $this->checked($request, ['name' => ['required', 'string', 'max:120']]);

        return $this->done(fn (string $actor) => app(TeamWriter::class)->update($teamId, $input, $actor), $request);
    }

    public function deleteTeam(Request $request, string $teamId): JsonResponse
    {
        OwnRow::orNotFound('teams', $teamId);

        return $this->done(fn (string $actor) => app(TeamWriter::class)->delete($teamId, $actor), $request);
    }

    /** FR-03 "membership (agents; direct or via team)": a team joins a queue and leaves it. */
    public function queueTeamAdd(Request $request, string $queueId): JsonResponse
    {
        OwnRow::orNotFound('queues', $queueId);
        /** @var array{team_id: string} $input */
        $input = $this->checked($request, ['team_id' => ['required', 'string', 'uuid']]);
        OwnRow::orNotFound('teams', $input['team_id']);

        return $this->done(fn (string $actor) => app(QueueWriter::class)->addTeam($queueId, $input['team_id'], $actor), $request);
    }

    public function queueTeamRemove(Request $request, string $queueId): JsonResponse
    {
        OwnRow::orNotFound('queues', $queueId);
        /** @var array{team_id: string} $input */
        $input = $this->checked($request, ['team_id' => ['required', 'string', 'uuid']]);
        OwnRow::orNotFound('teams', $input['team_id']);

        return $this->done(fn (string $actor) => app(QueueWriter::class)->removeTeam($queueId, $input['team_id'], $actor), $request);
    }

    /** @param  callable(string): string  $make  the id of what was made */
    private function made(callable $make, Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        try {
            return new JsonResponse(['ok' => true, 'id' => $make($user->identifier())], 201);
        } catch (OrgRefused $e) {
            return ProblemDetails::response(ErrorCode::RoutingRefused, 422, $e->getMessage(), extra: ['refusal_code' => $e->refusalCode]);
        }
    }

    /** @param  callable(string): void  $act */
    private function done(callable $act, Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        try {
            $act($user->identifier());
        } catch (OrgRefused $e) {
            return ProblemDetails::response(ErrorCode::RoutingRefused, 422, $e->getMessage(), extra: ['refusal_code' => $e->refusalCode]);
        }

        return new JsonResponse(['ok' => true]);
    }

    public function queueMemberAdd(Request $request, string $queueId): JsonResponse
    {
        OwnRow::orNotFound('queues', $queueId);

        return $this->memberDoor($request, fn (string $userId, User $user) => app(QueueWriter::class)->addMember($queueId, $userId, $user->identifier()));
    }

    public function queueMemberRemove(Request $request, string $queueId): JsonResponse
    {
        OwnRow::orNotFound('queues', $queueId);

        return $this->memberDoor($request, fn (string $userId, User $user) => app(QueueWriter::class)->removeMember($queueId, $userId, $user->identifier()));
    }

    public function teamMemberAdd(Request $request, string $teamId): JsonResponse
    {
        OwnRow::orNotFound('teams', $teamId);

        return $this->memberDoor($request, fn (string $userId, User $user) => app(TeamWriter::class)->addMember($teamId, $userId, $user->identifier()));
    }

    public function teamMemberRemove(Request $request, string $teamId): JsonResponse
    {
        OwnRow::orNotFound('teams', $teamId);

        return $this->memberDoor($request, fn (string $userId, User $user) => app(TeamWriter::class)->removeMember($teamId, $userId, $user->identifier()));
    }

    /** @param  callable(string, User): void  $act */
    private function memberDoor(Request $request, callable $act): JsonResponse
    {
        /** @var array{user_id: string} $input */
        $input = $this->checked($request, ['user_id' => ['required', 'string', 'uuid']]);
        /** @var User $user */
        $user = $request->user();
        // C-10: a person outside this tenant does not exist here (the same check giveAccess makes).
        if (! DB::table('users')->where('id', $input['user_id'])->exists()) {
            return ProblemDetails::response(ErrorCode::ResourceNotFound, 404, 'not found');
        }
        try {
            $act($input['user_id'], $user);
        } catch (OrgRefused $e) {
            return ProblemDetails::response(ErrorCode::RoutingRefused, 422, $e->getMessage(), extra: ['refusal_code' => $e->refusalCode]);
        }

        return new JsonResponse(['ok' => true]);
    }

    /** J04's "Give Verification access" — Doc 03's J04 one-act grant (DepartmentAccess). */
    public function giveAccess(Request $request, string $departmentId): JsonResponse
    {
        OwnRow::orNotFound('departments', $departmentId);
        /** @var array{user_id: string} $input */
        $input = $this->checked($request, ['user_id' => ['required', 'string', 'uuid']]);
        /** @var User $user */
        $user = $request->user();
        if (! DB::table('users')->where('id', $input['user_id'])->exists()) {
            return ProblemDetails::response(ErrorCode::ResourceNotFound, 404, 'not found');
        }
        try {
            app(DepartmentAccess::class)->grant($input['user_id'], $departmentId, $user->identifier());
        } catch (OrgRefused|\RuntimeException $e) {
            return ProblemDetails::response(ErrorCode::RoutingRefused, 422, RefusalText::of($e), extra: ['refusal_code' => $e instanceof OrgRefused ? $e->refusalCode : 'grant_refused']);
        }

        return new JsonResponse(['ok' => true]);
    }
}
