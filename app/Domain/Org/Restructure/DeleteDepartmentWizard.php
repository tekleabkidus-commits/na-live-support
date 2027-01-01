<?php

declare(strict_types=1);

namespace App\Domain\Org\Restructure;

use App\Domain\Org\Membership\EffectiveMembers;
use App\Domain\Org\Structure\QueueWriter;
use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Events\EventPublisher;
use App\Support\Rbac\CapabilityMapProvider;
use App\Support\Realtime\LiveConnections;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Doc 11 FR-18 "Delete department: requires reassigning its queues/tickets and updating rules
 * (guided wizard listing every reference: rules, bot routing tags, SLA policies, views); RG
 * department special-case per FR-01" / AC-07 / SEC-04 / SS-03.
 *
 * Every ticket of the department moves to a target queue in another live department — one for all, or a queue's own (Doc 06's
 * TransferTicket door per ticket: department + queue in one act, the operator's live scope
 * re-checked per chunk); every queue of the department is tombstoned (each `org.queue.deleted`,
 * the orphan net behind it); the RG special-case: when the department holds the tenant's is_rg
 * queue, a replacement RG target queue OUTSIDE the department is REQUIRED and becomes is_rg
 * after the old one is gone (FR-01 — Doc 08/09's routing contract never dangles); then the
 * department is tombstoned and `org.department.deleted` fires. Typed confirmation: the SAME
 * query (tickets of the department), recomputed at execute.
 */
final class DeleteDepartmentWizard
{
    public const WIZARD = 'delete_department';

    public function __construct(
        private readonly TenantContext $context,
        private readonly ReferenceInventory $inventory,
        private readonly ChunkedMover $mover,
        private readonly QueueWriter $queues,
        private readonly CapabilityMapProvider $maps,
        private readonly EventPublisher $events,
        private readonly AuditLogger $audit,
        private readonly EffectiveMembers $members,
        private readonly LiveConnections $connections,
        private readonly ReferenceRepointer $references,
    ) {}

    /** @return array<string, mixed> */
    public function preview(string $departmentId, User $operator): array
    {
        $inv = $this->inventory->forDepartment($departmentId, $operator);

        return $inv + [
            'choices' => [
                'target_queue_id' => ['required' => $inv['tickets']['total'] > 0, 'description' => 'a live queue in ANOTHER department every ticket moves to'],
                'rules' => array_map(static fn (array $r): array => ['id' => $r['id'], 'new_target_queue_id' => null], $inv['rules']),
                'bots' => array_map(static fn (array $b): array => ['id' => $b['id'], 'new_target_queue_id' => null], $inv['bots']),
                'sla_policies' => array_map(static fn (array $p): array => ['id' => $p['id'], 'new_target_queue_id' => null], $inv['sla_policies']),
                'replacement_rg_queue_id' => ['required' => (bool) $inv['target']['holds_rg_queue'], 'description' => 'the RG target queue outside this department (FR-01)'],
            ],
            'confirmation' => $this->inventory->confirmationFor($this->inventory->ticketsOfDepartment($departmentId)),
            'blocked' => $this->references->blocked($inv['rules'], $inv['sla_policies'], $operator),
        ];
    }

    /**
     * B5-J18: a queue of the department can send its tickets somewhere of its own; the others follow the one target.
     *
     * @param  list<string>  $going
     * @return array<string, string> queue that goes => queue its tickets move to
     */
    private function perQueue(mixed $choices, array $going): array
    {
        $out = [];
        foreach (is_array($choices) ? $choices : [] as $choice) {
            $from = is_array($choice) ? ($choice['queue_id'] ?? null) : null;
            $to = is_array($choice) ? ($choice['target_queue_id'] ?? null) : null;
            if (! is_string($from) || ! is_string($to) || $to === '') {
                continue;
            }
            if (! in_array($from, $going, true) || in_array($to, $going, true)) {
                throw new RestructureRefused('target_queue_invalid', 'the tickets of a queue of this department move to a queue in ANOTHER department');
            }
            $out[$from] = $to;
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $choices
     * @param  callable(int, int): void|null  $betweenChunks
     * @return array{moved: int, chunks: int, deleted_department_id: string, deleted_queue_ids: list<string>}
     */
    public function execute(string $departmentId, array $choices, string $typedConfirmation, User $operator, ?callable $betweenChunks = null): array
    {
        if (! $this->maps->verdictFor($operator, 'org.departments.manage')->allowed) {
            throw new RestructureRefused('forbidden', 'org.departments.manage required');
        }
        $inv = $this->inventory->forDepartment($departmentId, $operator);
        $expected = $this->inventory->confirmationFor($this->inventory->ticketsOfDepartment($departmentId));
        if ($typedConfirmation !== $expected) {
            throw new RestructureRefused('confirmation_stale', sprintf('the typed confirmation does not match the live count (%s)', $expected));
        }
        $targetRaw = $choices['target_queue_id'] ?? null;
        $target = is_string($targetRaw) ? $targetRaw : null;
        if ($inv['tickets']['total'] > 0 && $target === null) {
            throw new RestructureRefused('target_queue_required', 'this department holds tickets — choose the queue they move to');
        }
        if ($target !== null) {
            $targetDept = DB::table('queues')->where('id', $target)->whereNull('deleted_at')->where('is_active', true)->value('department_id');
            if (! is_string($targetDept) || $targetDept === $departmentId) {
                throw new RestructureRefused('target_queue_invalid', 'the target queue must be live, active and in ANOTHER department');
            }
        }
        $replacementRg = $choices['replacement_rg_queue_id'] ?? null;
        if ($inv['target']['holds_rg_queue']) {
            $rgDept = is_string($replacementRg) ? DB::table('queues')->where('id', $replacementRg)->whereNull('deleted_at')->where('is_active', true)->value('department_id') : null;
            if (! is_string($rgDept) || $rgDept === $departmentId) {
                throw new RestructureRefused('replacement_rg_required', 'this department holds the RG queue — a replacement RG target queue in another department is required (FR-01)');
            }
        }
        $going = array_column($inv['queues'], 'id');
        $perQueue = $this->perQueue($choices['queue_targets'] ?? null, $going);
        $this->references->assertChoices($inv['rules'], $inv['sla_policies'], $choices, $going, $target, $operator);
        $this->references->apply($inv['rules'], $inv['sla_policies'], $choices, $going, $departmentId, $target, $operator);

        $moved = ['moved' => 0, 'chunks' => 0];
        if ($target !== null) {   // a target with nothing to move is a no-op move (the counts were checked above)
            $moved = $this->mover->move(self::WIZARD, $departmentId, $this->inventory->ticketsOfDepartment($departmentId), $target, $operator, 'org.departments.manage', $betweenChunks, $inv['target']['holds_rg_queue'] ? $replacementRg : null, $departmentId, $perQueue);
        }

        $deletedQueues = [];
        DB::transaction(function () use ($departmentId, $inv, $target, $perQueue, $moved, $replacementRg, $choices, $operator, &$deletedQueues): void {
            /** @var list<string> $reached everyone whose reach this department was, read before the tombstones */
            $reached = DB::table('user_departments')->where('department_id', $departmentId)->whereNull('ended_at')->pluck('user_id')->all();
            foreach ($inv['queues'] as $q) {
                $reached = [...$reached, ...array_column($this->members->members($q['id']), 'user_id')];
            }
            foreach ($inv['queues'] as $q) {
                DB::table('queues')->where('id', $q['id'])->update(['is_active' => false, 'is_rg' => false, 'deleted_at' => DB::raw('clock_timestamp()'), 'updated_at' => DB::raw('clock_timestamp()')]);
                $this->audit->record('org.queue.deleted', 'queue', $q['id'], AuditActor::Staff, ['queue_id' => $q['id'], 'moved_to_queue_id' => $perQueue[$q['id']] ?? $target, 'moved_count' => $moved['moved'], 'via' => self::WIZARD], actorId: $operator->identifier());
                $this->events->publish('org.queue.deleted', ['tenant_id' => $this->context->tenantId(), 'queue_id' => $q['id']]);
                $deletedQueues[] = $q['id'];
            }
            if (is_string($replacementRg)) {
                $this->queues->update($replacementRg, ['is_rg' => true], $operator->identifier());
            }
            DB::table('departments')->where('id', $departmentId)->update(['is_active' => false, 'deleted_at' => DB::raw('clock_timestamp()'), 'updated_at' => DB::raw('clock_timestamp()')]);
            $this->audit->record('org.department.deleted', 'department', $departmentId, AuditActor::Staff, [
                'department_id' => $departmentId, 'replacement_rg_queue_id' => $replacementRg, 'moved_to_queue_id' => $target, 'moved_count' => $moved['moved'], 'queue_targets' => $perQueue,
                'rule_choices' => $choices['rules'] ?? [], 'bot_choices' => $choices['bots'] ?? [], 'sla_choices' => $choices['sla_policies'] ?? [],
            ], actorId: $operator->identifier());
            $this->events->publish('org.department.deleted', ['tenant_id' => $this->context->tenantId(), 'department_id' => $departmentId]);
            $this->connections->rightsChanged($reached); // Doc 07 SEC-01
        });
        if ($target === null) {
            $this->mover->progress(self::WIZARD, $departmentId, 0, 1, 0, 'done');   // nothing to move: the mover never ran, so the wizard says it ended
        }

        return $moved + ['deleted_department_id' => $departmentId, 'deleted_queue_ids' => $deletedQueues];
    }
}
