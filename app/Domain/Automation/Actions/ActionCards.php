<?php

declare(strict_types=1);

namespace App\Domain\Automation\Actions;

/**
 * Doc 12 §8 / FR-03 / BR-04 — the CLOSED card grammar of every action, enforced
 * where a rule is SAVED (RuleWriter) so the dry-run and the live chain read the
 * same shape: a field the action does not read, or no value in the one it needs,
 * is refused instead of failing in the log each time the rule fires. The
 * load-bearing line is send_sms_template: its card admits a template reference
 * and NOTHING ELSE — a `body`, `text` or `message` key cannot be stored, so "no
 * free-text SMS from rules" is a property of the data, not of a check at send
 * time (BR-04's "structurally impossible"). It asks for the fields only: whether
 * the queue, the macro or the tag exists is the action's own question.
 */
final class ActionCards
{
    /**
     * required = a value in each · one_of = a value in at least one · present = the key, its value may be empty
     *
     * @var array<string, array{required?: list<string>, one_of?: list<string>, present?: list<string>, optional?: list<string>}>
     */
    public const GRAMMAR = [
        'assign' => ['one_of' => ['queue_id', 'assignee_id']],
        'transfer_department' => ['required' => ['department_id'], 'optional' => ['queue_id']],
        'set_priority' => ['required' => ['priority']],
        'set_status' => ['required' => ['status']],
        'add_tags' => ['required' => ['tags']],
        'remove_tags' => ['required' => ['tags']],
        'set_custom_field' => ['required' => ['key'], 'present' => ['value']],
        'send_macro_reply' => ['required' => ['macro_id']],
        'add_note' => ['required' => ['body']],
        'notify' => ['one_of' => ['user_ids', 'role_ids'], 'optional' => ['category']],
        'send_sms_template' => ['required' => ['template_ref']],
        'webhook_out' => ['required' => ['destination_id']],
        'run_ai_task' => ['required' => ['task']],
        'escalate' => ['required' => ['reason'], 'optional' => ['target_id']],
        'suppress' => ['required' => ['reason']],
    ];

    /** The fields that hold a list of names; every other field holds one text. */
    private const LISTS = ['tags', 'user_ids', 'role_ids'];

    /** @param array<array-key, mixed> $action */
    public static function assertValid(array $action): void
    {
        $type = is_string($action['type'] ?? null) ? $action['type'] : '';
        $grammar = self::GRAMMAR[$type] ?? null;
        if ($grammar === null) {
            return; // the closed registry refuses the type itself (RuleWriter)
        }
        $allowed = array_merge(...array_values($grammar));
        $stray = array_map(strval(...), array_values(array_diff(array_keys($action), ['type'], $allowed)));
        if ($stray !== []) {
            throw new ActionCardRefused(sprintf(
                '%s card refuses key(s) %s — the card admits only [%s] (FR-03%s)',
                $type, implode(', ', $stray), implode(', ', $allowed),
                $type === 'send_sms_template' ? '; BR-04: no free-text SMS from rules' : '',
            ), $stray[0], ActionCardRefused::UNKNOWN_FIELD);
        }
        foreach ($grammar['required'] ?? [] as $key) {
            if (! self::filled($action, $key)) {
                throw new ActionCardRefused(sprintf('%s card needs a non-empty %s (FR-03)', $type, $key), $key, ActionCardRefused::FIELD_MISSING);
            }
        }
        foreach ($grammar['present'] ?? [] as $key) {
            if (! array_key_exists($key, $action)) {
                throw new ActionCardRefused(sprintf('%s card needs a %s, it may be empty (FR-03)', $type, $key), $key, ActionCardRefused::FIELD_MISSING);
            }
        }
        $oneOf = $grammar['one_of'] ?? [];
        if ($oneOf !== [] && array_filter($oneOf, static fn (string $key): bool => self::filled($action, $key)) === []) {
            throw new ActionCardRefused(
                $type === 'notify' ? 'notify card needs at least one user or role (FR-03)' : sprintf('%s card needs a non-empty %s (FR-03)', $type, implode(' or ', $oneOf)),
                $oneOf[0], ActionCardRefused::FIELD_MISSING,
            );
        }
        $task = $action['task'] ?? null;
        if ($type === 'run_ai_task' && ! in_array($task, RunAiTaskAction::TASKS, true)) {
            throw new ActionCardRefused(sprintf('run_ai_task card: "%s" is not one of the three catalog-bound tasks (FR-03)', is_string($task) ? $task : ''), 'task', ActionCardRefused::UNKNOWN_TASK);
        }
    }

    /**
     * What the editor asks for before it saves; the check above stays the judge.
     *
     * @return array<string, array{required: list<string>, one_of: list<string>, present: list<string>}>
     */
    public static function forEditor(): array
    {
        return array_map(static fn (array $grammar): array => [
            'required' => $grammar['required'] ?? [],
            'one_of' => $grammar['one_of'] ?? [],
            'present' => $grammar['present'] ?? [],
        ], self::GRAMMAR);
    }

    /** @param array<array-key, mixed> $action */
    private static function filled(array $action, string $key): bool
    {
        $value = $action[$key] ?? null;
        if (! in_array($key, self::LISTS, true)) {
            return is_string($value) && trim($value) !== '';
        }

        return is_array($value) && array_filter($value, static fn (mixed $v): bool => is_string($v) && trim($v) !== '') !== [];
    }
}
