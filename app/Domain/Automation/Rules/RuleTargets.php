<?php

declare(strict_types=1);

namespace App\Domain\Automation\Rules;

use Illuminate\Support\Facades\DB;

/**
 * Doc 11 FR-18 / Doc 12 FR-03 — which ACTIVE rules send tickets to a queue or a department. Read from the
 * revision that runs, not from a draft. A rule that is switched off sends nothing anywhere and is not listed.
 */
final class RuleTargets
{
    /** @return list<array{id: string, name: string, target_queue_id: string}> */
    public function toQueue(string $queueId): array
    {
        return array_map(static fn (array $rule): array => $rule + ['target_queue_id' => $queueId], $this->naming('queue_id', $queueId));
    }

    /** @return list<array{id: string, name: string, target_department_id: string}> */
    public function toDepartment(string $departmentId): array
    {
        return array_map(static fn (array $rule): array => $rule + ['target_department_id' => $departmentId], $this->naming('department_id', $departmentId));
    }

    /** @return array<string, mixed>|null the definition that runs now */
    public function running(string $ruleId): ?array
    {
        $definition = DB::table('automation_rules as r')->join('automation_rule_revisions as v', 'v.id', '=', 'r.active_revision_id')
            ->where('r.id', $ruleId)->where('r.active', true)->value('v.definition');
        /** @var array<string, mixed>|null $read */
        $read = is_string($definition) ? json_decode($definition, true, 32, JSON_THROW_ON_ERROR) : null;

        return $read;
    }

    /** @return list<array{id: string, name: string}> */
    private function naming(string $field, string $id): array
    {
        /** @var list<object{id: string, name: string}> $rows */
        $rows = DB::select(
            "SELECT r.id, r.name FROM automation_rules r JOIN automation_rule_revisions v ON v.id = r.active_revision_id
             WHERE r.active AND v.definition->'actions' @> ?::jsonb ORDER BY r.position, r.id",
            [json_encode([[$field => $id]], JSON_THROW_ON_ERROR)],
        );

        return array_map(static fn (object $row): array => ['id' => $row->id, 'name' => $row->name], $rows);
    }
}
