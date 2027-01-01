<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/AuditSupport.php';

/* Doc 17 FR-09, EC-08, US-01: saved investigations. */

it('FR-09: a question is saved, opened, shared, renamed and deleted, and each act is an entry', function (): void {
    [$tenant, $hana] = auditReader(name: 'Hana Fixture');
    [, $dawit] = auditReader(name: 'Dawit Fixture', tenant: $tenant);
    $id = auditDoor($tenant, $hana, 'POST', 'audit/investigations', ['name' => 'Role changes', 'filters' => ['module' => 'rbac']])->assertCreated()->json('id');

    $list = static fn ($who): array => auditPage($tenant, $who, 'audit/investigations')['items'];
    expect($list($hana))->toHaveCount(1)->and($list($hana)[0])->toMatchArray(['id' => $id, 'name' => 'Role changes', 'filters' => ['module' => 'rbac'], 'shared' => false, 'mine' => true, 'owner' => 'Hana Fixture', 'new_entries' => 0])
        ->and($list($dawit))->toBe([]);
    test()->actingAs($dawit, 'staff')->get('https://localhost/admin/audit/log?investigation='.$id)->assertNotFound();
    bindTenant($tenant);

    auditDoor($tenant, $hana, 'POST', "audit/investigations/{$id}/share", ['shared' => true])->assertOk();
    expect($list($dawit)[0])->toMatchArray(['shared' => true, 'mine' => false, 'owner' => 'Hana Fixture', 'last_viewed_at' => null, 'new_entries' => null]);
    foreach ([['POST', 'name', ['name' => 'Mine now']], ['POST', 'share', ['shared' => false]], ['DELETE', '', []]] as [$method, $act, $body]) {
        auditDoor($tenant, $dawit, $method, rtrim("audit/investigations/{$id}/{$act}", '/'), $body)->assertNotFound();      // only the owner
    }
    $page = auditPage($tenant, $dawit, 'audit/log?investigation='.$id);
    expect((array) $page['filters'])->toBe(['module' => 'rbac'])->and($page['investigation'])->toBe(['id' => $id, 'name' => 'Role changes']);

    auditDoor($tenant, $hana, 'POST', "audit/investigations/{$id}/name", ['name' => 'Access changes'])->assertOk();
    auditDoor($tenant, $hana, 'DELETE', "audit/investigations/{$id}")->assertOk();
    expect($list($hana))->toBe([])->and($list($dawit))->toBe([])
        ->and(DB::table('audit_log')->where('entity', 'audit_investigation')->orderBy('id')->pluck('action_key')->all())
        ->toBe(['audit.investigation.saved', 'audit.investigation.shared', 'audit.investigation.saved', 'audit.investigation.deleted']);
});

it('section 8: the list says how many entries are new since this person last looked', function (): void {
    [$tenant, $hana] = auditReader(name: 'Hana Fixture');
    [, $dawit] = auditReader(name: 'Dawit Fixture', tenant: $tenant);
    $id = auditDoor($tenant, $hana, 'POST', 'audit/investigations', ['name' => 'Role changes', 'filters' => ['module' => 'rbac'], 'shared' => true])->json('id');
    // In a test all entries carry the start of one transaction, so the look is put before them.
    DB::table('audit_investigation_views')->where('user_id', $hana->identifier())->update(['last_viewed_at' => DB::raw("now() - interval '1 hour'")]);
    auditEntry('rbac.role.created', entity: 'role');
    auditEntry('rbac.role.updated', entity: 'role');
    auditEntry('ticket.assigned');
    expect(auditPage($tenant, $hana, 'audit/investigations')['items'][0]['new_entries'])->toBe(2)
        ->and(auditPage($tenant, $dawit, 'audit/investigations')['items'][0]['new_entries'])->toBeNull();
    auditPage($tenant, $hana, 'audit/log?investigation='.$id);
    expect(auditPage($tenant, $hana, 'audit/investigations')['items'][0]['new_entries'])->toBe(0);
});

it('refuses filters the page does not know and names that are too short', function (): void {
    [$tenant, $hana] = auditReader();
    foreach ([['name' => 'x'], ['name' => 'Fine', 'filters' => ['actor' => 'nobody']], ['name' => 'Fine', 'filters' => ['actions' => ['no.such']]]] as $body) {
        auditDoor($tenant, $hana, 'POST', 'audit/investigations', $body)->assertStatus(422);
    }
    auditDoor($tenant, $hana, 'DELETE', 'audit/investigations/'.Str::uuid7())->assertNotFound();
});
