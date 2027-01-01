<?php

declare(strict_types=1);

use App\Domain\Inbox\ReadModels\ListProjector;
use App\Domain\Tickets\Escalation\EscalateTicket;
use App\Domain\Tickets\Escalation\EscalationPath;
use App\Domain\Tickets\Transfer\TransferTicket;
use App\Domain\Tickets\Transitions\TransitionRefused;
use App\Jobs\Tickets\TicketBulkJob;
use App\Models\Role;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Rbac\CapabilityCacheInvalidator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Doc 01 SEC-06 / C-10: these doors look the row up first. An id from the request that the company does not have is
 * refused in one way and nothing is written. The company's own id succeeds.
 */

/** @return array<string, string> one company with a row of every kind these doors name */
function bodyIdCompany(): array
{
    [$tenant, $conversation, $ticket] = ticketFixture('open');
    activateTenant($tenant);
    $id = $tenant->identifier();
    $message = reopenCustomerMessage($id, $conversation->identifier());
    app(ListProjector::class)->recomputeTicket($ticket->identifier());
    $rows = ['tenant' => $id, 'ticket' => $ticket->identifier(), 'message' => $message, 'department' => departmentFixture('Fixture Destination')];
    $add = static function (string $kind, string $table, array $values) use (&$rows, $id): void {
        $rows[$kind] = (string) Str::uuid7();
        DB::table($table)->insert(['id' => $rows[$kind], 'tenant_id' => $id] + $values);
    };
    $add('queue', 'queues', ['department_id' => $rows['department'], 'name' => 'Fixture Queue']);
    $add('team', 'teams', ['name' => 'Fixture Team']);
    $add('calendar', 'business_calendars', ['name' => 'Fixture Calendar', 'timezone' => 'Africa/Addis_Ababa', 'weekdays' => '{"1":[{"open":"08:00","close":"17:00"}]}', 'is_tenant_default' => false]);
    $add('policy', 'sla_policies', ['name' => 'Fixture Policy', 'position' => 900, 'clock_mode' => 'calendar', 'targets' => '{"urgent":{"first_response_s":600}}']);
    $add('form', 'forms', ['name' => 'Fixture Form']);

    return $rows;
}

/** A person with every permission and one scope; the fixture ticket is theirs, and so are its queue and department. */
function bodyIdActor(array $company, string $scope): User
{
    $role = Role::query()->create([
        'name' => 'Fixture '.$scope, 'color' => 'role-agent',
        'permissions' => array_column(require base_path('registries/permissions.php'), 'key'),
        'scopes' => array_fill_keys(['tickets', 'conversations', 'customers', 'reports'], $scope),
    ]);
    $actor = User::factory()->create();
    $actor->forceFill(['role_id' => $role->getKey()])->save();
    app(CapabilityCacheInvalidator::class)->forgetUser($actor);
    DB::table('user_departments')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $company['tenant'], 'user_id' => $actor->identifier(), 'department_id' => $company['department'], 'kind' => 'direct']);
    DB::table('team_members')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $company['tenant'], 'team_id' => $company['team'], 'user_id' => $actor->identifier()]);
    DB::table('queue_teams')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $company['tenant'], 'team_id' => $company['team'], 'queue_id' => $company['queue']]);
    DB::table('queue_members')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $company['tenant'], 'queue_id' => $company['queue'], 'user_id' => $actor->identifier(), 'kind' => 'direct']);
    DB::table('tickets')->where('id', $company['ticket'])->update(['assignee_id' => $actor->identifier(), 'department_id' => $company['department'], 'queue_id' => $company['queue']]);
    app(ListProjector::class)->recomputeTicket($company['ticket']);

    return $actor;
}

/** @return list<string> every table with a company column that the app role may read */
function bodyIdTables(): array
{
    return array_column(DB::select(<<<'SQL'
        SELECT c.relname FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
        JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'tenant_id'
        WHERE n.nspname = 'public' AND c.relkind IN ('r', 'p') AND NOT c.relispartition AND has_table_privilege(c.oid, 'SELECT')
        ORDER BY 1
        SQL), 'relname');
}

/** The whole content of a company, as one value per table. @return array<string, string> */
function bodyIdContent(string $tenantId): array
{
    return asTenant($tenantId, static function (): array {
        $content = [];
        foreach (bodyIdTables() as $table) {
            $content[$table] = json_encode(DB::table($table.' as z')->selectRaw('count(*) AS n, sum(hashtextextended(z::text, 0)) AS h')->first(), JSON_THROW_ON_ERROR);
        }

        return $content;
    });
}

/** @return list<string> the tables of this company in which the id stands */
function bodyIdFoundIn(string $tenantId, string $id): array
{
    return asTenant($tenantId, static fn (): array => array_values(array_filter(
        bodyIdTables(),
        static fn (string $table): bool => DB::table($table.' as z')->whereRaw('z::text LIKE ?', ['%'.$id.'%'])->exists(),
    )));
}

/** @return array{0: string, 1: string, 2: array<string, mixed>, 3: string, 4: string} method, address, body, kind of the id, answer */
function bodyIdRequest(string $door, array $own, string $id): array
{
    $rule = 'admin/workflow/';
    $with = static fn (array $action): array => ['name' => 'Fixture', 'trigger' => 'ticket.created', 'actions' => [$action]];
    $week = ['1' => [['open' => '08:00', 'close' => '17:00']]];

    return match ($door) {
        'ticket transfer' => ['POST', 'inbox/t/'.$own['ticket'].'/transfer', ['department_id' => $id], 'department', 'department_not_found: unknown department'],
        'ticket split' => ['POST', 'inbox/t/'.$own['ticket'].'/split', ['message_ids' => [$own['message']], 'department_id' => $id], 'department', 'department_not_found: unknown department'],
        'group transfer' => ['POST', 'inbox/bulk', ['action' => 'transfer', 'ticket_ids' => [$own['ticket']], 'params' => ['department_id' => $id]], 'department', 'unknown department'],
        'macro of a team' => ['POST', $rule.'macros', ['name' => 'Fixture', 'scope' => 'team', 'body' => 'Fixture', 'team_id' => $id], 'team', 'unknown team'],
        'business hours' => ['POST', $rule.'hours/calendars', ['name' => 'Fixture', 'timezone' => 'Africa/Addis_Ababa', 'weekdays' => $week, 'department_id' => $id], 'department', 'unknown department'],
        'new SLA policy' => ['POST', $rule.'sla/policies', ['name' => 'Fixture', 'targets' => ['urgent' => ['first_response_s' => 600]], 'clock_mode' => 'business_hours', 'calendar_id' => $id], 'calendar', 'unknown calendar'],
        'SLA policy' => ['POST', $rule.'sla/policies/'.$own['policy'], ['clock_mode' => 'business_hours', 'calendar_id' => $id], 'calendar', 'unknown calendar'],
        'escalation to a department' => ['POST', 'inbox/t/'.$own['ticket'].'/escalate', ['path' => 'department', 'target_id' => $id, 'reason' => 'Fixture reason, long enough'], 'department', 'department_not_found: unknown department'],
        'rule: assign to a queue' => ['POST', $rule.'rules', $with(['type' => 'assign', 'queue_id' => $id]), 'queue', 'unknown queue'],
        'rule: assign to a person' => ['POST', $rule.'rules', $with(['type' => 'assign', 'queue_id' => '', 'assignee_id' => $id]), 'person', 'unknown person'],
        'rule: transfer to a department' => ['POST', $rule.'rules', $with(['type' => 'transfer_department', 'department_id' => $id]), 'department', 'unknown department'],
        'rule: transfer to a queue' => ['POST', $rule.'rules', $with(['type' => 'transfer_department', 'department_id' => $own['department'], 'queue_id' => $id]), 'queue', 'unknown queue'],
        'rule: escalate to a person' => ['POST', $rule.'rules', $with(['type' => 'escalate', 'target_id' => $id, 'reason' => 'Fixture reason']), 'person', 'unknown person'],
        'rule: notify a person' => ['POST', $rule.'rules', $with(['type' => 'notify', 'user_ids' => [$own['person'], $id], 'role_ids' => []]), 'second person', 'unknown person'],
        'rule: notify a role' => ['POST', $rule.'rules', $with(['type' => 'notify', 'user_ids' => [], 'role_ids' => [$id]]), 'role', 'unknown role'],
        'rule: call a destination' => ['POST', $rule.'rules', $with(['type' => 'webhook_out', 'destination_id' => $id]), 'destination', 'unknown destination'],
        'rule: send a macro' => ['POST', $rule.'rules', $with(['type' => 'send_macro_reply', 'macro_id' => $id]), 'macro', 'unknown macro'],
        'changed rule' => ['POST', $rule.'rules/'.$own['rule'], $with(['type' => 'assign', 'queue_id' => $id]), 'queue', 'unknown queue'],
        'publish a form' => ['POST', $rule.'forms/'.$id.'/publish', ['schema' => minimalFormSchema()], 'form', 'not found'],
    };
}

it('refuses an id that the company does not have in one way and writes nothing', function (string $door, string $scope): void {
    config(['app.debug' => false]);
    $other = addressIdCompany();
    $own = addressIdCompany();
    $actor = bodyIdActor($own, $scope);
    $otherBefore = bodyIdContent($other['tenant']);
    $ownBefore = bodyIdContent($own['tenant']);
    $kind = bodyIdRequest($door, $own, '')[3];

    $ask = function (string $id) use ($door, $own, $actor): array {
        [$method, $address, $body] = bodyIdRequest($door, $own, $id);
        $answer = $this->actingAs($actor, 'staff')->json($method, 'https://localhost/'.$address, $body);
        bindTenant($own['tenant']);

        return [$answer->getStatusCode(), array_diff_key((array) $answer->json(), ['trace_id' => true])];
    };
    [$unknown, $foreign] = [$ask((string) Str::uuid7()), $ask($other[$kind])];

    expect($foreign)->toBe($unknown)
        // The form stands in the address, every other id in the body (C-10).
        ->and($foreign[0])->toBe($door === 'publish a form' ? 404 : 422)
        ->and(bodyIdFoundIn($own['tenant'], $other[$kind]))->toBe([])
        ->and(bodyIdContent($own['tenant']))->toBe($ownBefore)
        ->and(bodyIdContent($other['tenant']))->toBe($otherBefore)
        // With a narrower scope the scope check may answer first; it says the same for both ids.
        ->and($scope !== 'All' || $foreign[1]['detail'] === bodyIdRequest($door, $own, '')[4])->toBeTrue((string) json_encode($foreign[1]));

    $mine = $ask($own[$kind]);
    expect($mine[0])->toBeIn([200, 201], (string) json_encode($mine[1]))
        ->and(bodyIdContent($own['tenant']))->not->toBe($ownBefore)
        ->and(bodyIdContent($other['tenant']))->toBe($otherBefore);
})->with([
    'ticket transfer, All' => ['ticket transfer', 'All'],
    'ticket transfer, Team' => ['ticket transfer', 'Team'],
    'ticket transfer, Dept' => ['ticket transfer', 'Dept'],
    'ticket transfer, Own' => ['ticket transfer', 'Own'],
    'ticket split, All' => ['ticket split', 'All'],
    'ticket split, Team' => ['ticket split', 'Team'],
    'ticket split, Dept' => ['ticket split', 'Dept'],
    'ticket split, Own' => ['ticket split', 'Own'],
    'group transfer, All' => ['group transfer', 'All'],
    'group transfer, Team' => ['group transfer', 'Team'],
    'group transfer, Dept' => ['group transfer', 'Dept'],
    'group transfer, Own' => ['group transfer', 'Own'],
    'macro of a team' => ['macro of a team', 'All'],
    'business hours' => ['business hours', 'All'],
    'new SLA policy' => ['new SLA policy', 'All'],
    'SLA policy' => ['SLA policy', 'All'],
    'escalation to a department, All' => ['escalation to a department', 'All'],
    'escalation to a department, Team' => ['escalation to a department', 'Team'],
    'escalation to a department, Dept' => ['escalation to a department', 'Dept'],
    'escalation to a department, Own' => ['escalation to a department', 'Own'],
    'rule: assign to a queue' => ['rule: assign to a queue', 'All'],
    'rule: assign to a person' => ['rule: assign to a person', 'All'],
    'rule: transfer to a department' => ['rule: transfer to a department', 'All'],
    'rule: transfer to a queue' => ['rule: transfer to a queue', 'All'],
    'rule: escalate to a person' => ['rule: escalate to a person', 'All'],
    'rule: notify a person' => ['rule: notify a person', 'All'],
    'rule: notify a role' => ['rule: notify a role', 'All'],
    'rule: call a destination' => ['rule: call a destination', 'All'],
    'rule: send a macro' => ['rule: send a macro', 'All'],
    'changed rule' => ['changed rule', 'All'],
    'publish a form' => ['publish a form', 'All'],
]);

it('a chosen selection answers the same way and can still be used afterwards', function (): void {
    config(['app.debug' => false]);
    $other = bodyIdCompany();
    $own = bodyIdCompany();
    $actor = bodyIdActor($own, 'All');
    $token = $this->actingAs($actor, 'staff')->postJson('https://localhost/inbox/selections', ['view_key' => 'my_open'])->assertCreated()->json('id');
    $run = fn (string $department) => $this->actingAs($actor, 'staff')->postJson('https://localhost/inbox/selections/'.$token.'/execute', ['action' => 'transfer', 'params' => ['department_id' => $department]]);

    foreach ([(string) Str::uuid7(), $other['department']] as $id) {
        $run($id)->assertStatus(422)->assertJsonPath('detail', 'unknown department');
        bindTenant($own['tenant']);
        expect(bodyIdFoundIn($own['tenant'], $id))->toBe([]);
    }
    $run($own['department'])->assertOk()->assertJsonPath('resolved', 1);
});

it('a group job and a rule that already name such an id leave the ticket where it is', function (): void {
    $other = bodyIdCompany();
    $own = bodyIdCompany();
    $actor = bodyIdActor($own, 'All');
    $place = static fn (): object => DB::table('tickets')->where('id', $own['ticket'])->first(['department_id', 'queue_id']);
    $before = $place();

    foreach ([(string) Str::uuid7(), $other['department']] as $id) {
        $job = (string) Str::uuid7();
        DB::table('ticket_bulk_jobs')->insert(['id' => $job, 'tenant_id' => $own['tenant'], 'requested_by' => $actor->identifier(), 'action' => 'transfer', 'params' => json_encode(['department_id' => $id]), 'total' => 1]);
        DB::table('ticket_bulk_job_items')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $own['tenant'], 'bulk_job_id' => $job, 'ticket_id' => $own['ticket'], 'position' => 0]);
        TicketBulkJob::dispatchSync($job);
        bindTenant($own['tenant']);
        expect(DB::table('ticket_bulk_job_items')->where('bulk_job_id', $job)->value('status'))->toBe('failed')
            ->and(DB::table('ticket_bulk_job_items')->where('bulk_job_id', $job)->value('failure_reason'))->toBe('department_not_found')
            ->and($place())->toEqual($before);

        $ticket = Ticket::query()->findOrFail($own['ticket']);
        expect(fn () => app(TransferTicket::class)->transferBySystem($ticket, $id, 'rule:fixture'))->toThrow(TransitionRefused::class, 'unknown department');
        expect($place())->toEqual($before);
    }

    foreach ([(string) Str::uuid7(), $other['queue']] as $id) {
        $ticket = Ticket::query()->findOrFail($own['ticket']);
        expect(fn () => app(TransferTicket::class)->transferBySystem($ticket, $own['department'], 'rule:fixture', $id))->toThrow(TransitionRefused::class, 'unknown queue');
        expect(fn () => app(TransferTicket::class)->transfer($ticket, $own['department'], $actor, $id))->toThrow(TransitionRefused::class, 'unknown queue');
        expect($place())->toEqual($before);
    }
    $next = (string) Str::uuid7();
    DB::table('queues')->insert(['id' => $next, 'tenant_id' => $own['tenant'], 'department_id' => $own['department'], 'name' => 'Fixture Next']);
    app(TransferTicket::class)->transferBySystem(Ticket::query()->findOrFail($own['ticket']), $own['department'], 'rule:fixture', $next);
    expect($place()->queue_id)->toBe($next);
});

it('a deleted department is not there either', function (): void {
    $own = bodyIdCompany();
    $actor = bodyIdActor($own, 'All');
    $gone = departmentFixture('Fixture Gone');
    DB::table('departments')->where('id', $gone)->update(['deleted_at' => DB::raw('clock_timestamp()')]);

    $this->actingAs($actor, 'staff')->postJson('https://localhost/inbox/t/'.$own['ticket'].'/transfer', ['department_id' => $gone])
        ->assertStatus(422)->assertJsonPath('refusal_code', 'department_not_found');
});

/** Every door of the workflow and organization screens with an id in the address. @return array<string, string> route => kind of the row */
function addressIdDoors(): array
{
    return [
        'org.screens.department.update' => 'department', 'org.screens.department.reorder' => 'department', 'org.screens.department.access' => 'department',
        'org.screens.queue.update' => 'queue', 'org.screens.queue.deactivate' => 'queue',
        'org.screens.queue.member.add' => 'queue', 'org.screens.queue.member.remove' => 'queue',
        'org.screens.team.member.add' => 'team', 'org.screens.team.member.remove' => 'team',
        'workflow.rules.update' => 'rule', 'workflow.rules.activate' => 'rule', 'workflow.rules.deactivate' => 'rule', 'workflow.rules.reorder' => 'rule',
        'workflow.keyword_sets.update' => 'keyword set', 'workflow.destinations.update' => 'destination',
        'workflow.destinations.secret' => 'destination', 'workflow.destinations.test' => 'destination', 'workflow.destinations.remove' => 'destination', 'workflow.sla.update' => 'policy',
        'workflow.hours.update' => 'calendar', 'workflow.hours.holiday.add' => 'calendar', 'workflow.hours.holiday.remove' => 'holiday',
        'workflow.macros.update' => 'macro', 'workflow.macros.preview' => 'macro',
        'workflow.fields.update' => 'field', 'workflow.fields.deactivate' => 'field', 'workflow.fields.reactivate' => 'field',
        'workflow.forms.update' => 'form', 'workflow.forms.publish' => 'form',
    ];
}

/** @return array<string, string> bodyIdCompany() with the rows of the workflow screens */
function addressIdCompany(): array
{
    $rows = bodyIdCompany();
    $add = static function (string $kind, string $table, array $values) use (&$rows): void {
        $rows[$kind] = (string) Str::uuid7();
        DB::table($table)->insert(['id' => $rows[$kind], 'tenant_id' => $rows['tenant']] + $values);
    };
    $add('rule', 'automation_rules', ['name' => 'Fixture Rule', 'trigger' => 'ticket.created', 'position' => 900]);
    $add('keyword set', 'automation_keyword_sets', ['name' => 'Fixture Words']);
    $add('destination', 'automation_webhook_destinations', ['name' => 'Fixture Destination', 'url' => 'https://fixture.example/hook', 'host' => 'fixture.example', 'created_by' => User::factory()->create()->identifier()]);
    $add('holiday', 'business_calendar_holidays', ['calendar_id' => $rows['calendar'], 'date' => '2026-01-07', 'name' => 'Fixture Holiday']);
    $add('macro', 'macros', ['name' => 'Fixture Macro', 'scope' => 'tenant', 'kind' => 'macro', 'body' => 'Fixture']);
    $rows['person'] = User::factory()->create()->identifier();
    $rows['second person'] = User::factory()->create()->identifier();
    $rows['role'] = (string) Role::query()->create(['name' => 'Fixture Role', 'color' => 'role-agent', 'permissions' => ['tickets.view'], 'scopes' => ['tickets' => 'All']])->getKey();
    $add('field', 'field_definitions', ['entity' => 'ticket', 'key' => 'fixture_field', 'label' => '{"en":"Fixture"}', 'type' => 'text', 'position' => 900]);

    return $rows;
}

it('answers 404 to an address with an id that the company does not have, whatever the body says, and writes nothing', function (): void {
    config(['app.debug' => false]);
    $other = addressIdCompany();
    $own = addressIdCompany();
    $actor = bodyIdActor($own, 'All');
    $bodies = [[], ['user_id' => $actor->identifier(), 'position' => 1, 'name' => 'Fixture', 'date' => '2026-01-08', 'schema' => minimalFormSchema()]];
    $counted = [];
    Illuminate\Support\Facades\Event::listen(function (Illuminate\Log\Events\MessageLogged $line) use (&$counted): void {
        if (($line->context['metric'] ?? null) === 'security.cross_tenant_probe') {
            $counted[] = $line->context['route'] ?? 'no route';
        }
    });
    $ask = function (string $route, string $id, array $body) use ($own, $actor): array {
        $parameter = Illuminate\Support\Facades\Route::getRoutes()->getByName($route)?->parameterNames()[0];
        $answer = $this->actingAs($actor, 'staff')->postJson('https://localhost'.route($route, [$parameter => $id], false), $body);
        bindTenant($own['tenant']);

        return [$answer->getStatusCode(), array_diff_key((array) json_decode((string) $answer->getContent(), true), ['trace_id' => true])];
    };
    $otherBefore = bodyIdContent($other['tenant']);
    $ownBefore = bodyIdContent($own['tenant']);

    foreach (addressIdDoors() as $route => $kind) {
        foreach ($bodies as $body) {
            $counted = [];
            $unknown = $ask($route, (string) Str::uuid7(), $body);
            expect($counted)->toBe([$route], 'C-10: one line for one refused request')
                ->and($unknown[0])->toBe(404, $route)
                ->and($unknown[1]['code'])->toBe('resource_not_found', $route)
                ->and($ask($route, $other[$kind], $body))->toBe($unknown, $route)
                ->and($ask($route, 'not-an-id', $body))->toBe($unknown, $route);
        }
    }
    expect(bodyIdContent($own['tenant']))->toBe($ownBefore)
        ->and(bodyIdContent($other['tenant']))->toBe($otherBefore);

    // The company's own row is there: the door goes on to the body.
    foreach (addressIdDoors() as $route => $kind) {
        expect($ask($route, $own[$kind], ['name' => ['not', 'a', 'name']])[0])->not->toBe(404, $route);
    }
});

it('answers these addresses with 404 when the log cannot be written', function (): void {
    config(['app.debug' => false]);
    $own = addressIdCompany();
    $actor = bodyIdActor($own, 'All');
    $tried = 0;
    Illuminate\Support\Facades\Event::listen(function (Illuminate\Log\Events\MessageLogged $line) use (&$tried): void {
        $tried++;
        throw new RuntimeException('fixture: the log cannot be written');
    });

    foreach (array_keys(addressIdDoors()) as $route) {
        $parameter = Illuminate\Support\Facades\Route::getRoutes()->getByName($route)?->parameterNames()[0];
        $answer = $this->actingAs($actor, 'staff')->postJson('https://localhost'.route($route, [$parameter => (string) Str::uuid7()], false));
        bindTenant($own['tenant']);
        expect([$answer->getStatusCode(), $answer->json('code')])->toBe([404, 'resource_not_found'], $route);
    }
    expect($tried)->toBeGreaterThanOrEqual(count(addressIdDoors()));
});

it('a personal macro of a colleague is not there for another person', function (): void {
    $own = addressIdCompany();
    $colleague = User::factory()->create();
    DB::table('macros')->where('id', $own['macro'])->update(['scope' => 'personal', 'owner_id' => $colleague->identifier()]);
    $actor = bodyIdActor($own, 'All');

    foreach (['workflow.macros.update', 'workflow.macros.preview'] as $route) {
        $this->actingAs($actor, 'staff')->postJson('https://localhost'.route($route, ['macroId' => $own['macro']], false), ['name' => 'Fixture'])->assertNotFound();
        bindTenant($own['tenant']);
    }
    expect(DB::table('macros')->where('id', $own['macro'])->value('name'))->toBe('Fixture Macro');
});

it('a rule is not saved without a target, and can be edited when its target was deleted since', function (): void {
    $own = addressIdCompany();
    $actor = bodyIdActor($own, 'All');
    $save = function (string $address, array $action, string $name = 'Fixture') use ($own, $actor) {
        $answer = $this->actingAs($actor, 'staff')->postJson('https://localhost/admin/workflow/rules'.$address, ['name' => $name, 'trigger' => 'ticket.created', 'actions' => [$action]]);
        bindTenant($own['tenant']);

        return $answer;
    };

    // The editor adds an action with an empty target; it is chosen before the rule is saved (Doc 12 §8).
    expect($save('', ['type' => 'transfer_department', 'department_id' => ''])->assertStatus(422)->json('errors'))
        ->toBe(['actions.0.department_id' => ['field_missing']]);
    $rule = (string) $save('', ['type' => 'assign', 'queue_id' => $own['queue']])->assertOk()->json('rule_id');
    DB::table('queues')->where('id', $own['queue'])->update(['deleted_at' => DB::raw('clock_timestamp()')]);

    $save('/'.$rule, ['type' => 'assign', 'queue_id' => $own['queue']], 'Another name')->assertOk();
    expect(DB::table('automation_rules')->where('id', $rule)->value('name'))->toBe('Another name');
    // A new rule cannot name it any more.
    $save('', ['type' => 'assign', 'queue_id' => $own['queue']])->assertStatus(422);
});

it('a rule that escalates by itself refuses an unknown department, and the ticket keeps its status', function (): void {
    $other = bodyIdCompany();
    $own = bodyIdCompany();

    foreach ([(string) Str::uuid7(), $other['department']] as $id) {
        $ticket = Ticket::query()->findOrFail($own['ticket']);
        expect(fn () => app(EscalateTicket::class)->escalateBySystem($ticket, EscalationPath::department($id), 'Fixture reason, long enough', 'rule:fixture'))
            ->toThrow(TransitionRefused::class, 'unknown department');
        expect(DB::table('tickets')->where('id', $own['ticket'])->first(['status', 'escalation']))->toEqual((object) ['status' => 'open', 'escalation' => null]);
    }
    app(EscalateTicket::class)->escalateBySystem(Ticket::query()->findOrFail($own['ticket']), EscalationPath::department($own['department']), 'Fixture reason, long enough', 'rule:fixture');
    expect(DB::table('tickets')->where('id', $own['ticket'])->value('status'))->toBe('escalated');
});
