<?php

declare(strict_types=1);

use App\Domain\Automation\Engine\RuleCompiler;
use App\Domain\Automation\Rules\RuleWriter;
use App\Domain\Org\Restructure\DeleteDepartmentWizard;
use App\Domain\Org\Restructure\DeleteQueueWizard;
use App\Domain\Org\Restructure\RestructureRefused;
use App\Domain\Org\Seeding\OrganizationSeeder;
use App\Domain\Org\Structure\QueueWriter;
use App\Domain\Sla\Policies\PolicyWriter;
use App\Domain\Tickets\Creation\CreateTicket;
use App\Domain\Tickets\Creation\NewTicket;
use App\Domain\Tickets\Creation\TicketSource;
use App\Domain\Tickets\Guards\Move;
use App\Domain\Tickets\Placement\PlaceInQueue;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| Doc 11 FR-18 / US-05 / R-05, Doc 12's closing rows 9 and 10 (B5-J16, J17, J18): the wizard sees the rules and policies
| that really run, and carries the answer out on them. Nothing keeps pointing at what is gone.
|--------------------------------------------------------------------------
*/

const REFERENCE_KEYS = ['org.queues.manage', 'org.departments.manage', 'tickets.view', 'tickets.assign', 'tickets.department.change', 'automation.rules.edit', 'automation.rules.activate', 'sla.policies.edit'];

/** @return array{operator: User, payments: string, deposits: string, home: string, target: string, queue: string} */
function referenceScene(): array
{
    createTenant();
    app(OrganizationSeeder::class)->seed();
    $of = fn (string $slug): object => DB::table('departments')->where('slug', $slug)->first(['id', 'default_queue_id']);
    $operator = ticketActor(REFERENCE_KEYS, 'B5 Restructure Operator');

    return ['operator' => $operator, 'payments' => $of('payments')->id, 'deposits' => $of('deposits')->id, 'home' => $of('payments')->default_queue_id, 'target' => $of('deposits')->default_queue_id,
        'queue' => app(QueueWriter::class)->create($of('payments')->id, 'Promotions', $operator->identifier())];
}

/** @param list<array<string, mixed>> $actions */
function liveRule(User $author, string $name, array $actions): string
{
    $rules = app(RuleWriter::class);
    $made = $rules->create(['name' => $name, 'trigger' => 'ticket.created', 'actions' => $actions], $author);
    $rules->activate($made['rule_id'], $made['revision_id'], $author);

    return $made['rule_id'];
}

/** @return list<array<string, mixed>>|null what the engine runs for this rule now */
function runningActions(string $ruleId): ?array
{
    foreach (app(RuleCompiler::class)->activeRulesFor('ticket.created') as $rule) {
        if ($rule['id'] === $ruleId) {
            return $rule['actions'];
        }
    }

    return null;
}

function openTicketIn(string $department, string $queue): string
{
    [, $conversation] = conversationFixture();
    $ticket = app(CreateTicket::class)->create(new NewTicket($conversation, TicketSource::Agent, departmentId: $department));
    app(PlaceInQueue::class)->place($ticket, $queue, null, 'fixture', Move::RoutingRun);

    return $ticket->identifier();
}

it('the inventory lists the real rule, asks where it goes, points it there and switches the other one off — a draft nobody finished stays a draft (B5-J16, B5-J17)', function (): void {
    $s = referenceScene();
    $moves = liveRule($s['operator'], 'Bonus keyword', [['type' => 'assign', 'queue_id' => $s['queue']], ['type' => 'set_priority', 'priority' => 'high']]);
    $stops = liveRule($s['operator'], 'VIP bonus escalation', [['type' => 'assign', 'queue_id' => $s['queue']]]);
    app(RuleWriter::class)->edit($moves, ['actions' => [['type' => 'set_priority', 'priority' => 'low']]], $s['operator']);
    runningActions($moves);   // compiled and cached before the deletion

    $wizard = app(DeleteQueueWizard::class);
    expect(array_column($wizard->preview($s['queue'], $s['operator'])['rules'], 'name'))->toBe(['Bonus keyword', 'VIP bonus escalation'])
        ->and(fn () => $wizard->execute($s['queue'], [], 'DELETE', $s['operator']))->toThrow(RestructureRefused::class, 'rule_choice_required')
        ->and(fn () => $wizard->execute($s['queue'], ['rules' => [['id' => $moves, 'new_target_queue_id' => $s['queue']], ['id' => $stops, 'switch_off' => true]]], 'DELETE', $s['operator']))->toThrow(RestructureRefused::class, 'target_queue_invalid');
    expect(runningActions($stops))->not->toBeNull();   // a refusal changed nothing

    $wizard->execute($s['queue'], ['rules' => [['id' => $moves, 'new_target_queue_id' => $s['home']], ['id' => $stops, 'new_target_queue_id' => null, 'switch_off' => true]]], 'DELETE', $s['operator']);

    $now = runningActions($moves);
    expect($now[0]['queue_id'])->toBe($s['home'])->and($now[1])->toEqual(['type' => 'set_priority', 'priority' => 'high'])
        ->and(runningActions($stops))->toBeNull()
        ->and(DB::table('audit_log')->where('action_key', 'automation.rule.deactivated')->where('entity_id', $stops)->count())->toBe(1);
});

it('a person who may not change rules is told so before the wizard starts, and nothing is deleted (B5-J16, Doc 11 SEC-04)', function (): void {
    $s = referenceScene();
    liveRule($s['operator'], 'Bonus keyword', [['type' => 'assign', 'queue_id' => $s['queue']]]);
    $other = ticketActor(['org.queues.manage', 'tickets.view'], 'B5 No Rules');
    $wizard = app(DeleteQueueWizard::class);

    expect($wizard->preview($s['queue'], $other)['blocked'])->toBe('rules_permission_required')
        ->and($wizard->preview($s['queue'], $s['operator'])['blocked'])->toBeNull()
        ->and(fn () => $wizard->execute($s['queue'], ['rules' => []], 'DELETE', $other))->toThrow(RestructureRefused::class, 'rules_permission_required')
        ->and(DB::table('queues')->where('id', $s['queue'])->value('deleted_at'))->toBeNull();
});

it('a department goes: each queue to its own place, the rule that names the department and its SLA policy follow (B5-J18, Doc 11 FR-18)', function (): void {
    $s = referenceScene();
    $general = (string) DB::table('departments')->where('slug', 'general')->value('default_queue_id');
    $byDepartment = liveRule($s['operator'], 'Refund form', [['type' => 'transfer_department', 'department_id' => $s['payments']]]);
    $policy = app(PolicyWriter::class)->create(['name' => 'Payments in 15 minutes', 'match_conditions' => ['department_id' => $s['payments'], 'priority' => 'high'], 'targets' => ['high' => ['first_response_s' => 900]], 'clock_mode' => 'calendar'], $s['operator']->identifier());
    DB::table('sla_policies')->where('id', $policy)->update(['active' => true]);
    [$main, $promo] = [openTicketIn($s['payments'], $s['home']), openTicketIn($s['payments'], $s['queue'])];

    $wizard = app(DeleteDepartmentWizard::class);
    $seen = $wizard->preview($s['payments'], $s['operator']);
    expect(collect($seen['queues'])->pluck('open', 'id')->all())->toEqual([$s['home'] => 1, $s['queue'] => 1])
        ->and(array_column($seen['rules'], 'name'))->toBe(['Refund form'])
        ->and(array_column($seen['sla_policies'], 'name'))->toContain('Payments in 15 minutes');

    $choices = ['target_queue_id' => $s['target'], 'rules' => [['id' => $byDepartment, 'new_target_queue_id' => $s['target']]]];
    expect(fn () => $wizard->execute($s['payments'], $choices + ['queue_targets' => [['queue_id' => $s['queue'], 'target_queue_id' => $s['home']]]], 'MOVE 2 TICKETS', $s['operator']))->toThrow(RestructureRefused::class, 'target_queue_invalid');
    $wizard->execute($s['payments'], $choices + ['queue_targets' => [['queue_id' => $s['queue'], 'target_queue_id' => $general]]], 'MOVE 2 TICKETS', $s['operator']);

    expect(DB::table('tickets')->where('id', $main)->value('queue_id'))->toBe($s['target'])
        ->and(DB::table('tickets')->where('id', $promo)->value('queue_id'))->toBe($general)
        ->and(runningActions($byDepartment))->toEqual([['type' => 'transfer_department', 'department_id' => $s['deposits'], 'queue_id' => $s['target']]])
        ->and(json_decode((string) DB::table('sla_policies')->where('id', $policy)->value('match_conditions'), true))->toEqual(['department_id' => $s['deposits'], 'priority' => 'high']);
});

it('a policy of a department without tickets is asked for, and can be switched off (B5-J18, R-05)', function (): void {
    $s = referenceScene();
    $policy = app(PolicyWriter::class)->create(['name' => 'Payments in 15 minutes', 'match_conditions' => ['department_id' => $s['payments']], 'targets' => ['normal' => ['first_response_s' => 900]], 'clock_mode' => 'calendar'], $s['operator']->identifier());
    DB::table('sla_policies')->where('id', $policy)->update(['active' => true]);
    $wizard = app(DeleteDepartmentWizard::class);

    expect(fn () => $wizard->execute($s['payments'], [], 'DELETE', $s['operator']))->toThrow(RestructureRefused::class, 'policy_choice_required');
    $wizard->execute($s['payments'], ['sla_policies' => [['id' => $policy, 'new_target_queue_id' => null, 'switch_off' => true]]], 'DELETE', $s['operator']);
    expect((bool) DB::table('sla_policies')->where('id', $policy)->value('active'))->toBeFalse();
});
