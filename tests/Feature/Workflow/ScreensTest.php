<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| Doc 12 §8/§9 (S12 step 14) — Backoffice → Workflow: the seven pages render
| under their catalog keys with server-localized copy (every string a key,
| en + am), every mutation door carries the operator's question to the
| step-1…13 writer and hands refusals back as RFC 9457 (C-04), and the
| pages are UNREACHABLE without the key (404-shaped denials are Doc 03's).
|--------------------------------------------------------------------------
*/

/**
 * A bound + ACTIVE tenant (the staff chain's tenant.state gate), a ticket, and the actor.
 * After every HTTP round-trip the request middleware CLEARS the tenant context (Doc 01
 * EC-01's clear-on-release), so a test re-binds before any direct DB read — `$db()`.
 *
 * @return array{0: User, 1: object, 2: object, 3: Closure}
 */
function workflowScene(array $keys = []): array
{
    [$tenant, , $ticket] = ticketFixture('open');
    activateTenant($tenant);
    $user = $keys === [] ? grantAllPermissions(ticketActor([], 'Workflow Admin')) : ticketActor($keys, 'Workflow Scoped '.implode('+', $keys));
    app(App\Support\Rbac\CapabilityCacheInvalidator::class)->forgetUser($user);
    $db = function () use ($tenant): void {
        app(App\Support\Tenancy\TenantContext::class)->clear();
        bindTenant($tenant);
    };

    return [$user, $tenant, $ticket, $db];
}

function workflowAdmin(array $keys = []): User
{
    return workflowScene($keys)[0];
}

it('renders all seven surfaces + the hub for a full-map admin, each with the workflow.ui bundle and its capability map', function (): void {
    $admin = workflowAdmin();
    foreach ([
        '/admin/workflow' => 'Workflow/Hub', '/admin/workflow/rules' => 'Workflow/Rules', '/admin/workflow/sla' => 'Workflow/Sla',
        '/admin/workflow/hours' => 'Workflow/Hours', '/admin/workflow/macros' => 'Workflow/Macros', '/admin/workflow/fields' => 'Workflow/Fields',
        '/admin/workflow/forms' => 'Workflow/Forms', '/admin/workflow/csat' => 'Workflow/Csat',
    ] as $url => $component) {
        $response = $this->actingAs($admin, 'staff')->get('https://localhost'.$url);
        $response->assertOk();
        $page = $response->viewData('page');
        expect($page['component'])->toBe($component, $url)
            ->and($page['props']['copy']['nav']['workflow'])->toBe('Workflow')
            ->and($page['props']['can'])->toBeArray();
    }
});

it('every page is gated by its catalog key — a viewer without it is refused (no invented key, the CLOSED catalog)', function (): void {
    $stranger = workflowAdmin(['tickets.view']);
    foreach (['/admin/workflow', '/admin/workflow/rules', '/admin/workflow/sla', '/admin/workflow/hours', '/admin/workflow/macros', '/admin/workflow/fields', '/admin/workflow/forms', '/admin/workflow/csat'] as $url) {
        $status = $this->actingAs($stranger, 'staff')->get('https://localhost'.$url)->status();
        expect(in_array($status, [403, 404], true))->toBeTrue("{$url} answered {$status} to a viewer without the key");
    }
});

it('rules: create → edit (draft revision) → dry-run against a recent event (truth badges) → activate → reorder → deactivate, all through RuleWriter/DryRunner; a bad card refuses 422 with the writer\'s own words', function (): void {
    [$admin, $tenant, $ticket, $db] = workflowScene();
    $as = fn () => $this->actingAs($admin, 'staff');
    $created = $as()->postJson('https://localhost/admin/workflow/rules', ['name' => 'Screen rule', 'trigger' => 'ticket.created', 'conditions' => ['all' => []], 'actions' => [['type' => 'add_tags', 'tags' => ['screen']]]]);
    $created->assertOk();
    $ruleId = $created->json('rule_id');
    $editor = $as()->get('https://localhost/admin/workflow/rules/'.$ruleId);
    $editor->assertOk();
    expect($editor->viewData('page')['props']['rule']['name'])->toBe('Screen rule');

    $refused = $as()->postJson('https://localhost/admin/workflow/rules/'.$ruleId, ['name' => 'Screen rule', 'trigger' => 'ticket.created', 'actions' => [['type' => 'send_sms_template', 'template_ref' => 't', 'body' => 'free text']]]);
    $refused->assertStatus(422);
    expect($refused->json('detail'))->toContain('no free-text SMS');

    $edited = $as()->postJson('https://localhost/admin/workflow/rules/'.$ruleId, ['name' => 'Screen rule v2', 'trigger' => 'ticket.created', 'conditions' => ['all' => [['fact' => 'ticket.status', 'op' => 'equals', 'value' => 'open']]], 'actions' => [['type' => 'add_note', 'body' => 'from the screen']]]);
    $edited->assertOk();
    $revisionId = $edited->json('revision_id');

    $db();
    $eventId = publishTicketCreated($tenant, $ticket);
    $row = DB::table('outbox')->where('event_id', $eventId)->first();
    DB::table('events')->insertOrIgnore(['id' => $eventId, 'tenant_id' => $row->tenant_id, 'name' => $row->name, 'schema_version' => $row->schema_version ?? 1, 'payload' => $row->payload]);
    $dry = $as()->postJson('https://localhost/admin/workflow/rules/dry-run', ['event_id' => $eventId, 'definition' => ['conditions' => ['all' => [['fact' => 'ticket.status', 'op' => 'equals', 'value' => 'open']]], 'actions' => [['type' => 'add_note', 'body' => 'x']]]]);
    $dry->assertOk();
    expect($dry->json('matched'))->toBeTrue()->and($dry->json('trace.0.matched'))->toBeTrue()->and($dry->json('trace.0.actual'))->toBe('open')->and($dry->json('actions.0.would_run'))->toBeTrue();

    $as()->postJson('https://localhost/admin/workflow/rules/'.$ruleId.'/activate', ['revision_id' => $revisionId])->assertOk();
    $db();
    expect((bool) DB::table('automation_rules')->where('id', $ruleId)->value('active'))->toBeTrue();
    $second = $as()->postJson('https://localhost/admin/workflow/rules', ['name' => 'Second', 'trigger' => 'ticket.created', 'conditions' => ['all' => []], 'actions' => []])->json('rule_id');
    $as()->postJson('https://localhost/admin/workflow/rules/'.$second.'/reorder', ['position' => 1])->assertOk();
    $db();
    expect((int) DB::table('automation_rules')->where('id', $second)->value('position'))->toBe(1)
        ->and((int) DB::table('automation_rules')->where('id', $ruleId)->value('position'))->toBe(2);
    $as()->postJson('https://localhost/admin/workflow/rules/'.$ruleId.'/deactivate', [])->assertOk();
    $db();
    expect((bool) DB::table('automation_rules')->where('id', $ruleId)->value('active'))->toBeFalse();
    expect((int) DB::table('audit_log')->whereIn('action_key', ['automation.rule.created', 'automation.rule.updated', 'automation.rule.activated', 'automation.rule.deactivated'])->count())->toBeGreaterThanOrEqual(5);
});

it('rules: a card with a wrong or a missing field answers 422 and names the field, on create and on edit; the editor knows the fields (Doc 12 §8)', function (): void {
    [$admin] = workflowScene();
    $as = fn () => $this->actingAs($admin, 'staff');
    $rule = ['name' => 'Screen rule', 'trigger' => 'ticket.created', 'conditions' => ['all' => []]];
    $good = ['type' => 'add_note', 'body' => 'fine'];
    $ruleId = $as()->postJson('https://localhost/admin/workflow/rules', $rule + ['actions' => [$good]])->assertOk()->json('rule_id');

    foreach (['', '/'.$ruleId] as $door) {
        $wrong = $as()->postJson('https://localhost/admin/workflow/rules'.$door, $rule + ['actions' => [$good, ['type' => 'set_priority', 'priority' => 'high', 'level' => 'high']]]);
        $wrong->assertStatus(422);
        expect($wrong->json('errors'))->toBe(['actions.1.level' => ['unknown_field']]);

        $missing = $as()->postJson('https://localhost/admin/workflow/rules'.$door, $rule + ['actions' => [['type' => 'assign', 'queue_id' => '']]]);
        $missing->assertStatus(422);
        expect($missing->json('errors'))->toBe(['actions.0.queue_id' => ['field_missing']]);

        $unknown = $as()->postJson('https://localhost/admin/workflow/rules'.$door, $rule + ['actions' => [$good, ['type' => 'assign', 'queue_id' => (string) Illuminate\Support\Str::uuid7()]]]);
        $unknown->assertStatus(422);
        expect($unknown->json('detail'))->toBe('unknown queue')
            ->and($unknown->json('errors'))->toBe(['actions.1.queue_id' => ['unknown_target']]);
    }

    $fields = $as()->get('https://localhost/admin/workflow/rules/'.$ruleId)->viewData('page')['props']['action_fields'];
    expect(array_keys($fields))->toEqualCanonicalizing(App\Domain\Automation\Actions\ActionRegistry::TYPES)
        ->and($fields['set_priority'])->toBe(['required' => ['priority'], 'one_of' => [], 'present' => []])
        ->and($fields['assign'])->toBe(['required' => [], 'one_of' => ['queue_id', 'assignee_id'], 'present' => []])
        ->and($fields['set_custom_field'])->toBe(['required' => ['key'], 'one_of' => [], 'present' => ['value']])
        ->and(array_keys((array) __('workflow.ui.rules.card_missing', [], 'en')))->toEqualCanonicalizing(array_keys($fields))
        ->and(array_keys((array) __('workflow.ui.rules.card_missing', [], 'am')))->toEqualCanonicalizing(array_keys($fields));
});

it('rules: a stored rule with a field its card does not have still opens, activates and switches off; only saving it again is refused', function (): void {
    [$admin, $tenant, , $db] = workflowScene();
    $as = fn () => $this->actingAs($admin, 'staff');
    $door = 'https://localhost/admin/workflow/rules';
    $rule = ['name' => 'Old rule', 'trigger' => 'ticket.created', 'conditions' => ['all' => []], 'actions' => [['type' => 'set_priority', 'priority' => 'high']]];
    $ruleId = $as()->postJson($door, $rule)->assertOk()->json('rule_id');
    $db();
    $old = ['type' => 'set_priority', 'level' => 'high'];
    $revisionId = (string) Illuminate\Support\Str::uuid7();
    DB::table('automation_rule_revisions')->insert([
        'id' => $revisionId, 'tenant_id' => $tenant->identifier(), 'rule_id' => $ruleId, 'author_id' => $admin->identifier(),
        'definition' => json_encode(['trigger' => 'ticket.created', 'conditions' => ['all' => []], 'actions' => [$old], 'run_window' => null]),
    ]);

    $as()->postJson($door.'/'.$ruleId.'/activate', ['revision_id' => $revisionId])->assertOk();
    $as()->get($door)->assertOk();
    $editor = $as()->get($door.'/'.$ruleId)->assertOk();
    expect($editor->viewData('page')['props']['definition']['actions'])->toBe([$old]);
    $as()->postJson($door.'/'.$ruleId.'/deactivate')->assertOk();
    $db();
    expect((bool) DB::table('automation_rules')->where('id', $ruleId)->value('active'))->toBeFalse();

    $as()->postJson($door.'/'.$ruleId, ['actions' => [$old]] + $rule)->assertStatus(422)->assertJsonPath('errors', ['actions.0.level' => ['unknown_field']]);
});

it('rules: moving a rule to the place where it stands answers normally, and leaves no event and no audit entry', function (): void {
    [$admin, , , $db] = workflowScene();
    $door = 'https://localhost/admin/workflow/rules';
    $make = fn (string $name): string => $this->actingAs($admin, 'staff')->postJson($door, ['name' => $name, 'trigger' => 'ticket.created', 'conditions' => ['all' => []], 'actions' => []])->assertOk()->json('rule_id');
    [$first, $second] = [$make('First'), $make('Second')];
    $db();
    $told = static fn (): array => [DB::table('audit_log')->where('action_key', 'automation.rule.updated')->count(), DB::table('outbox')->where('name', 'automation.rule.changed')->count()];
    $before = $told();

    $this->actingAs($admin, 'staff')->postJson($door.'/'.$second.'/reorder', ['position' => 2])->assertOk()->assertExactJson(['ok' => true]);

    $db();
    expect($told())->toBe($before)
        ->and(DB::table('automation_rules')->orderBy('position')->pluck('id')->all())->toBe([$first, $second]);
});

it('webhook destinations + keyword sets from the rules surface: an internal target refuses with the ssrf_refused code in errors; a set is created and retired', function (): void {
    [$admin, , , $db] = workflowScene();
    $as = fn () => $this->actingAs($admin, 'staff');
    $bad = $as()->postJson('https://localhost/admin/workflow/webhook-destinations', ['name' => 'x', 'url' => 'https://10.0.0.1/hook']);
    $bad->assertStatus(422);
    expect($bad->json('errors.url.0'))->toBe('ssrf_refused');
    $good = $as()->postJson('https://localhost/admin/workflow/webhook-destinations', ['name' => 'CRM', 'url' => 'https://hooks.example.test/x']);
    $good->assertOk();
    $as()->postJson('https://localhost/admin/workflow/webhook-destinations/'.$good->json('id'), ['active' => false])->assertOk();
    $set = $as()->postJson('https://localhost/admin/workflow/keyword-sets', ['name' => 'Payout words', 'keywords' => "payout\nwithdrawal"]);
    $set->assertOk();
    $as()->postJson('https://localhost/admin/workflow/keyword-sets/'.$set->json('id'), ['active' => false])->assertOk();
    $db();
    expect((bool) DB::table('automation_keyword_sets')->where('id', $set->json('id'))->value('active'))->toBeFalse();
});

it('SLA + hours: a policy is created through PolicyWriter, the live example sentence answers from the clock library in the tenant zone, a calendar with holidays lands through CalendarWriter', function (): void {
    [$admin, , , $db] = workflowScene();
    $as = fn () => $this->actingAs($admin, 'staff');
    $calendar = $as()->postJson('https://localhost/admin/workflow/hours/calendars', ['name' => 'Addis office', 'timezone' => 'Africa/Addis_Ababa', 'weekdays' => ['1' => [['open' => '08:00', 'close' => '17:00']], '2' => [['open' => '08:00', 'close' => '17:00']], '3' => [['open' => '08:00', 'close' => '17:00']]], 'is_tenant_default' => true]);
    $calendar->assertOk();
    $calendarId = $calendar->json('id');
    $as()->postJson('https://localhost/admin/workflow/hours/calendars/'.$calendarId.'/holidays', ['date' => '2026-09-11', 'name' => 'Enkutatash', 'recurring_yearly' => true])->assertOk();
    $db();
    expect((int) DB::table('business_calendar_holidays')->where('calendar_id', $calendarId)->count())->toBe(1);

    $example = $as()->postJson('https://localhost/admin/workflow/sla/example', ['calendar_id' => $calendarId, 'target_seconds' => 2400, 'created_at' => '2026-09-01T17:00:00+03:00']);
    $example->assertOk();
    expect($example->json('sentence'))->toContain('08:40');

    $policy = $as()->postJson('https://localhost/admin/workflow/sla/policies', ['name' => 'Standard', 'match_conditions' => [], 'targets' => ['normal' => ['first_response_s' => 2400, 'resolution_s' => 86400]], 'clock_mode' => 'calendar', 'calendar_id' => $calendarId]);
    $policy->assertOk();
    $page = $as()->get('https://localhost/admin/workflow/sla')->viewData('page');
    expect(collect($page['props']['policies'])->pluck('name')->all())->toContain('Standard');
});

it('macros + fields + forms + CSAT: each surface\'s doors land through their writers; preview answers T-06 parity; a form publishes v1; the CSAT settings write through the registry', function (): void {
    [$admin, , $ticket] = workflowScene();
    $as = fn () => $this->actingAs($admin, 'staff');
    $macro = $as()->postJson('https://localhost/admin/workflow/macros', ['name' => 'Payout ETA', 'scope' => 'personal', 'body' => 'Hi {{customer.name}}, ticket {{ticket.number}}']);
    $macro->assertOk();
    $ticketId = $ticket->identifier();
    $preview = $as()->postJson('https://localhost/admin/workflow/macros/'.$macro->json('id').'/preview', ['ticket_id' => $ticketId]);
    $preview->assertOk();
    expect($preview->json('text'))->toContain('#');

    $field = $as()->postJson('https://localhost/admin/workflow/fields', ['entity' => 'ticket', 'key' => 'payout_method', 'label' => ['en' => 'Payout method', 'am' => 'የክፍያ ዘዴ'], 'type' => 'dropdown', 'options' => [['value' => 'telebirr', 'label' => ['en' => 'Telebirr', 'am' => 'ቴሌብር']]]]);
    $field->assertOk();
    $used = $as()->getJson('https://localhost/admin/workflow/fields/ticket/payout_method/where-used');
    $used->assertOk();
    expect($used->json('forms'))->toBe([]);

    $form = $as()->postJson('https://localhost/admin/workflow/forms', ['name' => 'Withdrawal issue']);
    $form->assertOk();
    $schema = minimalFormSchema();
    $blocks = $as()->postJson('https://localhost/admin/workflow/forms/'.$form->json('id').'/preview', ['schema' => $schema]);
    $blocks->assertOk();
    expect($blocks->json('blocks'))->toBe([]);
    $published = $as()->postJson('https://localhost/admin/workflow/forms/'.$form->json('id').'/publish', ['schema' => $schema]);
    $published->assertOk();
    expect($published->json('version'))->toBe(1);
    $builder = $as()->get('https://localhost/admin/workflow/forms/'.$form->json('id'));
    $builder->assertOk();
    expect($builder->viewData('page')['props']['versions'][0]['version'])->toBe(1);

    $as()->postJson('https://localhost/admin/workflow/csat', ['cooldown_hours' => 48, 'comment_prompt_enabled' => false])->assertOk();
    $csat = $as()->get('https://localhost/admin/workflow/csat')->viewData('page');
    expect($csat['props']['settings']['cooldown_hours'])->toBe(48)->and($csat['props']['settings']['comment_prompt_enabled'])->toBeFalse();
});

it('§14: every workflow.ui string resolves in en AND am (the bundle ships both; machine am → R-14)', function (): void {
    $flatten = function (array $tree, string $prefix = '') use (&$flatten): array {
        $keys = [];
        foreach ($tree as $key => $value) {
            $keys = array_merge($keys, is_array($value) ? $flatten($value, $prefix.$key.'.') : [$prefix.$key]);
        }

        return $keys;
    };
    /** @var array<string, mixed> $en */
    $en = __('workflow.ui', [], 'en');
    foreach ($flatten($en) as $key) {
        expect(__('workflow.ui.'.$key, [], 'am'))->not->toBe('workflow.ui.'.$key, "workflow.ui.{$key} missing in am")
            ->and(__('workflow.ui.'.$key, [], 'en'))->toBeString();
    }
});

it('Doc 03 FR-03: the macros page offers sample tickets only from inside the person\'s own ticket scope, and none to a person who may not view tickets', function (): void {
    [$tenant, , $hidden] = ticketFixture('open');
    activateTenant($tenant);
    $agent = inboxScopedActor('Own', 'Macro Samples Own');
    $agent->role()->first()?->update(['permissions' => ['tickets.view', 'macros.personal.manage']]);
    [$mine] = inboxTicketRow($tenant->identifier(), anotherConversation($tenant->identifier(), 'macro-mine'), 'open', ['assignee_id' => $agent->identifier()]);
    $lead = ticketActor(['tickets.view', 'macros.personal.manage'], 'Macro Samples All');
    $writer = ticketActor(['macros.personal.manage'], 'Macro Samples No Tickets');

    $samples = function (User $who): array {
        app(App\Support\Rbac\CapabilityCacheInvalidator::class)->forgetUser($who);
        $page = $this->withoutVite()->actingAs($who, 'staff')->get('https://localhost/admin/workflow/macros')->assertOk()->viewData('page');

        return collect($page['props']['sample_tickets'])->pluck('id')->sort()->values()->all();
    };

    expect($samples($agent))->toBe([$mine->identifier()], 'the page showed the number and subject of a ticket outside the scope')
        ->and($samples($lead))->toBe(collect([$hidden->identifier(), $mine->identifier()])->sort()->values()->all())
        ->and($samples($writer))->toBe([]);
});

/** Two people who may write macros; only the second may also manage the shared ones. */
function macroPeople(string $suffix): array
{
    $agent = ticketActor(['tickets.view', 'macros.personal.manage'], 'Macro Agent '.$suffix);
    $manager = ticketActor(['tickets.view', 'macros.personal.manage', 'macros.shared.manage', 'automation.rules.view'], 'Macro Manager '.$suffix);

    return [$agent, $manager];
}

it('Doc 12 FR-14: a team or company macro needs macros.shared.manage — to make one and to change one', function (string $scope): void {
    [$tenant] = ticketFixture('open');
    activateTenant($tenant);
    [$agent, $manager] = macroPeople('Shared '.$scope);
    $team = asTenant($tenant, function () use ($tenant): string {
        $id = (string) Illuminate\Support\Str::uuid7();
        DB::table('teams')->insert(['id' => $id, 'tenant_id' => $tenant->identifier(), 'name' => json_encode(['en' => 'Fixture Team'], JSON_THROW_ON_ERROR)]);

        return $id;
    });
    $definition = ['name' => 'Shared text', 'scope' => $scope, 'body' => 'the first text', 'team_id' => $scope === 'team' ? $team : null];
    $post = fn (User $who, string $path, array $body) => $this->actingAs($who, 'staff')->postJson('https://localhost/admin/workflow/macros'.$path, $body);

    $denied = [];
    Illuminate\Support\Facades\Event::listen(Illuminate\Log\Events\MessageLogged::class, function ($log) use (&$denied): void {
        if ($log->message === 'rbac.check_denied') {
            $denied[] = [$log->context['permission'], $log->context['actor_id']];
        }
    });
    $refused = $post($agent, '', $definition);
    expect($refused->status())->toBe(403)->and($refused->json('permission'))->toBe('macros.shared.manage');
    expect($denied)->toBe([['macros.shared.manage', $agent->identifier()]], 'the refusal left no record (Doc 03 FR-11)');
    $id = $post($manager, '', $definition)->assertOk()->json('id');

    foreach ([['body' => 'changed'], ['active' => false], ['name' => 'changed']] as $change) {
        $post($agent, '/'.$id, $change)->assertStatus(403);
    }
    asTenant($tenant, fn () => expect((array) DB::table('macros')->where('id', $id)->first(['name', 'body', 'active']))
        ->toBe(['name' => 'Shared text', 'body' => 'the first text', 'active' => true])
        ->and(DB::table('macros')->count())->toBe(1));

    $post($manager, '/'.$id, ['body' => 'the second text'])->assertOk();
    asTenant($tenant, fn () => expect(DB::table('macros')->where('id', $id)->value('body'))->toBe('the second text'));
})->with(['team', 'tenant']);

it('Doc 12 FR-14: a personal macro belongs to its owner — for anybody else it reads as one that does not exist, on the list, in the preview and on a change', function (): void {
    [$tenant, , $ticket] = ticketFixture('open');
    activateTenant($tenant);
    [$agent, $manager] = macroPeople('Personal');
    $post = fn (User $who, string $path, array $body) => $this->actingAs($who, 'staff')->postJson('https://localhost/admin/workflow/macros'.$path, $body);
    $own = $post($agent, '', ['name' => 'My text', 'scope' => 'personal', 'body' => 'private words'])->assertOk()->json('id');
    $shared = $post($manager, '', ['name' => 'Our text', 'scope' => 'tenant', 'body' => 'shared words'])->assertOk()->json('id');
    $missing = (string) Illuminate\Support\Str::uuid7();
    $same = fn ($response): array => [$response->status(), array_diff_key((array) $response->json(), ['trace_id' => 1])];

    expect($same($post($manager, '/'.$own, ['body' => 'changed'])))->toBe($same($post($manager, '/'.$missing, ['body' => 'changed'])))
        ->and($same($post($manager, '/'.$own.'/preview', ['ticket_id' => $ticket->identifier()])))->toBe($same($post($manager, '/'.$missing.'/preview', ['ticket_id' => $ticket->identifier()])))
        ->and($post($manager, '/'.$own, ['body' => 'changed'])->status())->toBe(404);

    $listed = fn (User $who): array => collect($this->withoutVite()->actingAs($who, 'staff')->get('https://localhost/admin/workflow/macros')->assertOk()->viewData('page')['props']['macros'])->pluck('id')->sort()->values()->all();
    expect($listed($manager))->toBe([$shared], 'the page showed the text of another person\'s own macro')
        ->and($listed($agent))->toBe(collect([$own, $shared])->sort()->values()->all());

    // The hub's card counts the same macros as the page behind it.
    $counts = $this->withoutVite()->actingAs($manager, 'staff')->get('https://localhost/admin/workflow')->assertOk()->viewData('page')['props']['counts'];
    expect([$counts['macros'], $counts['macros_personal'], $counts['macros_shared']])->toBe([1, 0, 1]);

    $post($agent, '/'.$own, ['body' => 'my new words'])->assertOk();
    asTenant($tenant, fn () => expect(DB::table('macros')->where('id', $own)->value('body'))->toBe('my new words'));
});

it('Doc 03 FR-03: the macro preview fills in a ticket only from inside the person\'s own scope; any other ticket answers like one that does not exist', function (): void {
    [$tenant, , $hidden] = ticketFixture('open');
    activateTenant($tenant);
    $agent = inboxScopedActor('Own', 'Macro Preview Own');
    $agent->role()->first()?->update(['permissions' => ['tickets.view', 'macros.personal.manage']]);
    $writer = ticketActor(['macros.personal.manage'], 'Macro Preview No Tickets');
    foreach ([$agent, $writer] as $who) {
        app(App\Support\Rbac\CapabilityCacheInvalidator::class)->forgetUser($who);
    }
    [$mine] = inboxTicketRow($tenant->identifier(), anotherConversation($tenant->identifier(), 'preview-mine'), 'open', ['assignee_id' => $agent->identifier()]);

    $preview = function (User $who, string $ticketId): array {
        $id = $this->actingAs($who, 'staff')->postJson('https://localhost/admin/workflow/macros', ['name' => 'Probe', 'scope' => 'personal', 'body' => '{{customer.name}} {{ticket.number}} {{custom.payout}}'])->assertOk()->json('id');
        $answer = $this->actingAs($who, 'staff')->postJson('https://localhost/admin/workflow/macros/'.$id.'/preview', ['ticket_id' => $ticketId]);

        return [$answer->status(), $answer->json('text'), $answer->json('variables')];
    };

    $missing = $preview($agent, (string) Illuminate\Support\Str::uuid7());
    expect($missing[0])->toBe(200)
        ->and($preview($agent, $hidden->identifier()))->toBe($missing, 'the preview filled in a ticket outside the scope')
        ->and($preview($writer, $mine->identifier()))->toBe($missing, 'the preview filled in a ticket for a person who may not view tickets')
        ->and($preview($agent, ''))->toBe($missing)
        ->and($preview($agent, $mine->identifier())[2]['ticket.number'])->toBe('#'.$mine->getAttribute('number'));
});
