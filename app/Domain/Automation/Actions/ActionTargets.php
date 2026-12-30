<?php

declare(strict_types=1);

namespace App\Domain\Automation\Actions;

use App\Support\Database\OwnRow;

/**
 * Doc 12 FR-03, C-10: the rows that the actions of a rule name are looked up when the rule is saved. Whether
 * an action has a target at all is the question of its card (ActionCards).
 */
final class ActionTargets
{
    /** [action type, its field, table, word for the refusal] */
    private const NAMED = [
        ['assign', 'queue_id', 'queues', 'queue'],
        ['assign', 'assignee_id', 'users', 'person'],
        ['transfer_department', 'department_id', 'departments', 'department'],
        ['transfer_department', 'queue_id', 'queues', 'queue'],
        ['escalate', 'target_id', 'users', 'person'],
        ['notify', 'user_ids', 'users', 'person'],
        ['notify', 'role_ids', 'roles', 'role'],
        ['webhook_out', 'destination_id', 'automation_webhook_destinations', 'destination'],
        ['send_macro_reply', 'macro_id', 'macros', 'macro'],
    ];

    /**
     * What the rule names already is not asked again: a queue that was deleted since must not stop an edit of the name.
     *
     * @param  array<array-key, mixed>  $actions
     * @param  array<array-key, mixed>  $already  the actions of the rule before this edit
     */
    public static function assertKnown(array $actions, array $already = []): void
    {
        $known = self::named($already);
        foreach (self::named($actions) as $key => [$table, $word, $id, $field, $position]) {
            if (! isset($known[$key]) && ! OwnRow::exists($table, $id)) {
                throw new ActionCardRefused('unknown '.$word, $field, ActionCardRefused::UNKNOWN_TARGET, $position);
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $actions
     * @return array<string, array{0: string, 1: string, 2: mixed, 3: string, 4: int}>
     */
    private static function named(array $actions): array
    {
        $named = [];
        foreach (array_filter(array_values($actions), 'is_array') as $position => $action) {
            foreach (self::NAMED as [$type, $field, $table, $word]) {
                if (($action['type'] ?? null) !== $type) {
                    continue;
                }
                foreach ((array) ($action[$field] ?? []) as $id) {
                    if ($id !== '' && $id !== null) {
                        $named[$table.':'.(is_scalar($id) ? (string) $id : 'not an id')] = [$table, $word, $id, $field, $position];
                    }
                }
            }
        }

        return $named;
    }
}
