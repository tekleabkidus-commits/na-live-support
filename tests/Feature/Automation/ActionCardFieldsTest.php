<?php

declare(strict_types=1);

use App\Domain\Automation\Actions\ActionCards;
use App\Domain\Automation\Actions\ActionRegistry;
use App\Domain\Automation\Rules\RuleWriter;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| Doc 12 §8 — the rule editor checks every action card before it is saved
|--------------------------------------------------------------------------
|
| An action with a wrong or a missing field cannot do its work: without this check the owner
| saw a saved, active rule, and only its log said that the action failed, every time.
| A rule that is stored already is not touched; the check runs when somebody saves it again.
*/

/**
 * The rows behind the short names in the cards below, in a new company.
 *
 * @return array<string, string>
 */
function cardTargets(): array
{
    $tenant = activateTenant(createTenant());
    $user = User::factory()->create()->identifier();
    $department = departmentFixture('Fixture Department');
    $ids = [
        'u' => $user, 'd' => $department,
        'q' => (string) DB::table('departments')->where('id', $department)->value('default_queue_id'),
        'r' => (string) Role::query()->create(['name' => 'Fixture Role', 'color' => 'role-agent', 'permissions' => ['tickets.view'], 'scopes' => ['tickets' => 'All']])->getKey(),
        'm' => (string) Str::uuid7(), 'w' => (string) Str::uuid7(),
    ];
    DB::table('macros')->insert(['id' => $ids['m'], 'tenant_id' => $tenant->identifier(), 'name' => 'Fixture Macro', 'scope' => 'tenant', 'kind' => 'macro', 'body' => 'Fixture']);
    DB::table('automation_webhook_destinations')->insert(['id' => $ids['w'], 'tenant_id' => $tenant->identifier(), 'name' => 'Fixture Destination', 'url' => 'https://fixture.example/hook', 'host' => 'fixture.example', 'created_by' => $user]);

    return $ids;
}

/** @param array<string, mixed> $action */
function saveOneAction(array $action): string
{
    $ids = cardTargets();
    foreach (array_diff_key($action, ['type' => true, 'value' => true]) as $field => $value) {
        $action[$field] = is_array($value) ? array_map(static fn (string $v): string => $ids[$v] ?? $v, $value) : ($ids[$value] ?? $value);
    }

    return app(RuleWriter::class)->create([
        'name' => 'Fixture card', 'trigger' => 'ticket.created', 'conditions' => ['all' => []], 'actions' => [$action],
    ], grantAllPermissions(ticketActor([])))['rule_id'];
}

const GOOD_CARDS = [
    'assign' => ['queue_id' => 'q'],
    'transfer_department' => ['department_id' => 'd'],
    'set_priority' => ['priority' => 'high'],
    'set_status' => ['status' => 'open'],
    'add_tags' => ['tags' => ['vip']],
    'remove_tags' => ['tags' => ['vip']],
    'set_custom_field' => ['key' => 'stake', 'value' => ''],
    'send_macro_reply' => ['macro_id' => 'm'],
    'add_note' => ['body' => 'note'],
    'notify' => ['role_ids' => ['r']],
    'send_sms_template' => ['template_ref' => 't'],
    'webhook_out' => ['destination_id' => 'w'],
    'run_ai_task' => ['task' => 'summarize_thread'],
    'escalate' => ['reason' => 'a reason that is long enough'],
    'suppress' => ['reason' => 'complaint'],
];

it('knows the fields of every action type', function (): void {
    $types = array_keys(ActionCards::GRAMMAR);
    sort($types);
    $registered = ActionRegistry::TYPES;
    sort($registered);
    expect($types)->toBe($registered)->and(array_keys(GOOD_CARDS))->toEqualCanonicalizing($registered);
});

it('saves a card with its own fields', function (string $type): void {
    $rule = saveOneAction(['type' => $type] + GOOD_CARDS[$type]);

    expect(DB::table('automation_rules')->where('id', $rule)->exists())->toBeTrue();
})->with(array_keys(GOOD_CARDS));

it('refuses a field the card does not have', function (string $type): void {
    expect(fn () => saveOneAction(['type' => $type, 'level' => 'high'] + GOOD_CARDS[$type]))
        ->toThrow(InvalidArgumentException::class, 'refuses key(s) level');
})->with(array_keys(GOOD_CARDS));

it('refuses a card without its field', function (string $type): void {
    expect(fn () => saveOneAction(['type' => $type]))->toThrow(InvalidArgumentException::class, $type.' card needs');
})->with(array_keys(GOOD_CARDS));

it('refuses a card whose field is empty', function (array $action): void {
    expect(fn () => saveOneAction($action))->toThrow(InvalidArgumentException::class, 'card needs');
})->with([
    'no queue picked' => [['type' => 'assign', 'queue_id' => '']],
    'no department picked' => [['type' => 'transfer_department', 'department_id' => '']],
    'only blanks' => [['type' => 'add_note', 'body' => '  ']],
    'no tag' => [['type' => 'add_tags', 'tags' => []]],
    'a tag as text' => [['type' => 'add_tags', 'tags' => 'vip']],
    'a list as priority' => [['type' => 'set_priority', 'priority' => ['high']]],
    'no field picked' => [['type' => 'set_custom_field', 'key' => '', 'value' => 'x']],
]);

it('takes the second way to name a target', function (array $action): void {
    expect(saveOneAction($action))->toBeString();
})->with([
    'a named agent' => [['type' => 'assign', 'assignee_id' => 'u']],
    'an agent, the queue left open' => [['type' => 'assign', 'queue_id' => '', 'assignee_id' => 'u']],
    'a department and its queue' => [['type' => 'transfer_department', 'department_id' => 'd', 'queue_id' => 'q']],
    'an escalation target' => [['type' => 'escalate', 'reason' => 'a reason that is long enough', 'target_id' => 'u']],
]);
