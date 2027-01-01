<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/AuditSupport.php';

/*
| Doc 17 FR-07, BR-04, US-05, AC-04 and Doc 16's provenance line: the history of one object inside
| its own screen, for people without the audit permission.
*/

it('FR-07/US-05: whoever may open a customer reads its routine history; a sensitive entry is a line that says so and no more', function (): void {
    [$tenant, $agent] = auditReader(['customers.view'], 'Agent Fixture');
    [, $officer] = auditReader(['customers.view', 'audit.view', 'customers.rg_flag.view'], 'Officer Fixture', $tenant);
    $sara = User::factory()->create(['name' => 'Sara Fixture']);
    $customer = enforcedCustomer($tenant->identifier(), '2026-06-01 10:00:00+00');
    auditEntry('customer.rg_flag.set', ['reason' => 'fixture: asked for a limit'], $sara, $customer, 'customer');
    auditEntry('customer.merged', ['merged_id' => (string) Str::uuid7()], $sara, $customer, 'customer');
    auditEntry('customer.blocked', ['reason' => 'fixture: rude', 'old' => ['blocked' => false], 'new' => ['blocked' => true]], $sara, $customer, 'customer');

    $agentSees = auditDoor($tenant, $agent, 'GET', "history/customer/{$customer}")->assertOk()->json('entries');
    $lines = array_values(array_filter($agentSees, static fn (array $e): bool => ($e['elided'] ?? false) !== true));
    expect(array_column($lines, 'action'))->toContain('customer.blocked')
        ->and($lines[array_search('customer.blocked', array_column($lines, 'action'), true)])->toMatchArray(['reason' => 'fixture: rude', 'ip' => null, 'user_agent' => null, 'trace' => null, 'actor' => ['type' => 'staff', 'id' => $sara->identifier(), 'label' => 'Sara Fixture']])
        ->and(count(array_filter($agentSees, static fn (array $e): bool => ($e['elided'] ?? false) === true)))->toBe(1)      // the merge; the RG entry is absent
        ->and(json_encode($agentSees))->not->toContain('merged')->not->toContain('rg_flag')->not->toContain('asked for a limit');

    $officerSees = auditDoor($tenant, $officer, 'GET', "history/customer/{$customer}")->json('entries');
    expect(array_column($officerSees, 'action'))->toContain('customer.merged')->toContain('customer.rg_flag.set')->and($officerSees[0]['trace'])->not->toBeNull();
});

it('C-10: a history opens only for somebody who may open the object itself', function (): void {
    [$tenant, $agent] = auditReader(['tickets.view'], 'Agent Fixture');
    $customer = enforcedCustomer($tenant->identifier(), '2026-06-01 10:00:00+00');
    auditDoor($tenant, $agent, 'GET', "history/customer/{$customer}")->assertForbidden();
    foreach (['role/'.$agent->role_id, 'user/'.$agent->identifier(), 'kb_article/'.Str::uuid7(), 'settings?keys[]=business.hours'] as $path) {
        auditDoor($tenant, $agent, 'GET', 'history/'.$path)->assertForbidden();
    }
    [, $viewer] = auditReader(['customers.view', 'admin.roles.view', 'admin.users.view', 'kb.articles.edit', 'tickets.view'], 'Viewer', $tenant);
    foreach (['customer', 'role', 'user', 'kb_article', 'ticket'] as $type) {
        auditDoor($tenant, $viewer, 'GET', "history/{$type}/".Str::uuid7())->assertNotFound();
        auditDoor($tenant, $viewer, 'GET', "history/{$type}/no-id")->assertNotFound();
    }
    $foreign = createTenant();
    $foreignCustomer = asTenant($foreign, static fn (): string => enforcedCustomer($foreign->identifier(), '2026-06-01 10:00:00+00'));
    bindTenant($tenant);
    auditDoor($tenant, $viewer, 'GET', "history/customer/{$foreignCustomer}")->assertNotFound();
});

it('FR-07: a role, a person, an article and a ticket have a history of their own', function (): void {
    [$tenant, $viewer] = auditReader(['audit.view', 'admin.roles.view', 'admin.users.view', 'kb.articles.edit', 'tickets.view'], 'Viewer');
    $sara = User::factory()->create(['name' => 'Sara Fixture']);
    auditEntry('rbac.role.updated', [], $sara, $viewer->role_id, 'role');
    auditEntry('rbac.user.role_changed', ['new_role_id' => $viewer->role_id], $sara, $sara->identifier(), 'user');
    auditEntry('ticket.assigned', ['new_assignee_id' => $sara->identifier()], $viewer);              // a ticket she got is not her access

    $keys = static fn (string $path): array => array_column(auditDoor($tenant, $viewer, 'GET', 'history/'.$path)->assertOk()->json('entries'), 'action');
    expect($keys('role/'.$viewer->role_id))->toBe(['rbac.user.role_changed', 'rbac.role.updated'])
        ->and($keys('user/'.$sara->identifier()))->toBe(['rbac.user.role_changed']);
});

it('US-05: "what else happened in this request" shows what the reader may see and counts the rest', function (): void {
    [$tenant, $agent] = auditReader(['customers.view'], 'Agent Fixture');
    $sara = User::factory()->create(['name' => 'Sara Fixture']);
    $customer = enforcedCustomer($tenant->identifier(), '2026-06-01 10:00:00+00');
    bindTenant($tenant);
    $entry = auditEntry('customer.blocked', ['reason' => 'fixture: rude'], $sara, $customer, 'customer');
    auditEntry('rbac.role.created', [], $sara, entity: 'role');

    $trace = auditDoor($tenant, $agent, 'GET', "history/customer/{$customer}/{$entry->id}/trace")->assertOk();
    expect(array_column($trace->json('entries'), 'action'))->toBe(['customer.blocked'])->and($trace->json('hidden'))->toBe(1);
    auditDoor($tenant, $agent, 'GET', "history/customer/{$customer}/".Str::uuid7().'/trace')->assertNotFound();
});

it('Doc 16: a setting says who changed it last and when, never its value', function (): void {
    [$tenant, $reader] = auditReader(['settings.view'], 'Settings Reader');
    $sara = User::factory()->create(['name' => 'Sara Fixture']);
    foreach (['quiet_hours', 'secret-value-fixture'] as $value) {
        auditEntry('tenant.setting_changed', ['key' => 'sms.quiet_hours', 'old' => 'x', 'new' => $value], $sara, null, 'tenant_setting');
    }
    $answer = auditDoor($tenant, $reader, 'GET', 'history/settings?keys[]=sms.quiet_hours&keys[]=never.changed')->assertOk();
    expect($answer->json('settings'))->toHaveKeys(['sms.quiet_hours'])->toHaveCount(1)
        ->and($answer->json('settings')['sms.quiet_hours'])->toMatchArray(['by' => 'Sara Fixture', 'actor_type' => 'staff'])
        ->and($answer->getContent())->not->toContain('secret-value-fixture');
});

it('C-07: a long history goes on from a cursor', function (): void {
    [$tenant, $agent] = auditReader(['customers.view'], 'Agent Fixture');
    $sara = User::factory()->create();
    $customer = enforcedCustomer($tenant->identifier(), '2026-06-01 10:00:00+00');
    for ($i = 0; $i < 25; $i++) {
        auditEntry('customer.blocked', ['reason' => "fixture {$i}"], $sara, $customer, 'customer');
    }
    $first = auditDoor($tenant, $agent, 'GET', "history/customer/{$customer}");
    $second = auditDoor($tenant, $agent, 'GET', "history/customer/{$customer}?cursor=".$first->json('next'));
    $all = array_column([...$first->json('entries'), ...$second->json('entries')], 'id');
    expect($first->json('entries'))->toHaveCount(20)->and(array_unique($all))->toHaveCount(DB::table('audit_log')->where('entity_id', $customer)->count())->and($second->json('next'))->toBeNull();
});
