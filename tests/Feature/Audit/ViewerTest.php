<?php

declare(strict_types=1);

use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

require_once __DIR__.'/AuditSupport.php';

/*
| Doc 17 FR-06, FR-08, T-07, SEC-02, SEC-06, EC-08, AC-02, AC-04: who sees which entries of the
| audit log, and the questions the page can ask.
*/

/** The action keys that a question brings back, newest first. */
function auditKeys(App\Models\Tenant $tenant, User $user, string $query = ''): array
{
    return array_column(auditDoor($tenant, $user, 'GET', 'audit/entries?'.$query)->assertOk()->json('entries'), 'action');
}

it('FR-06/AC-04: only audit.view opens the page and its answers; everybody else is refused at every door', function (): void {
    [$tenant, $reader] = auditReader();
    [, $other] = auditReader(['tickets.view', 'customers.view'], 'No Audit', $tenant);
    $paths = ['audit/log', 'audit/investigations', 'audit/holds', 'audit/integrity', 'audit/entries', 'audit/entries/count', 'audit/people', 'audit/holds/list', 'audit/days', 'audit/traces/'.Str::uuid7()];
    foreach ($paths as $path) {
        auditDoor($tenant, $other, 'GET', $path)->assertForbidden();
    }
    foreach (['audit/exports', 'audit/exports/list', 'audit/holds/preview?scope=tenant'] as $path) {
        auditDoor($tenant, $reader, 'GET', $path)->assertForbidden();       // FR-06: export and holds need audit.export
    }
    auditDoor($tenant, $reader, 'GET', 'audit/entries')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
});

it('EC-08: losing audit.view stops the next request, without waiting for a cache', function (): void {
    [$tenant, $reader] = auditReader();
    auditDoor($tenant, $reader, 'GET', 'audit/entries')->assertOk();
    DB::table('roles')->where('id', $reader->role_id)->update(['permissions' => json_encode(['tickets.view'])]);
    auditDoor($tenant, $reader, 'GET', 'audit/entries')->assertForbidden();
});

it('AC-02: no route can change or delete an entry', function (): void {
    $writing = collect(Route::getRoutes()->getRoutes())
        ->filter(static fn ($r): bool => array_diff($r->methods(), ['GET', 'HEAD', 'OPTIONS']) !== [] && preg_match('#audit[/-](log|entries|entry)|history/#', $r->uri()) === 1)
        ->map(static fn ($r): string => $r->uri())->all();
    expect($writing)->toBe([]);
});

it('FR-08: every filter finds its entries and nothing else', function (): void {
    [$tenant, $reader] = auditReader();
    $sara = User::factory()->create(['name' => 'Sara Fixture']);
    $ticket = (string) Str::uuid7();
    $customer = (string) Str::uuid7();
    auditEntry('ticket.priority_changed', ['customer_id' => $customer], $sara, $ticket);
    auditEntry('rbac.role.created', ['name' => 'Night shift'], $sara, (string) Str::uuid7(), 'role');
    $request = request();
    $request->server->set('REMOTE_ADDR', '192.0.2.44');
    app(AuditLogger::class)->record('customer.blocked', 'customer', $customer, AuditActor::Staff, ['reason' => 'fixture: rude'], actorId: $sara->identifier());
    auditEntry('sms.gateway.circuit_reset', entity: 'sms_gateway');

    $today = DB::scalar("SELECT (now() AT TIME ZONE 'UTC')::date::text");
    foreach ([
        'actor='.$sara->identifier() => ['customer.blocked', 'rbac.role.created', 'ticket.priority_changed'],
        'actor_type=staff&object_type=sms_gateway' => ['sms.gateway.circuit_reset'],
        'module=rbac' => ['rbac.role.created'],
        'actions[]=customer.blocked&actions[]=rbac.role.created' => ['customer.blocked', 'rbac.role.created'],
        "object_type=customer&object={$customer}" => ['customer.blocked', 'ticket.priority_changed'],   // also as a secondary object
        "object={$ticket}" => ['ticket.priority_changed'],
        'object_type=role' => ['rbac.role.created'],
        'object=C-'.strtoupper(substr($customer, -8)) => ['customer.blocked'],                          // by its label
        'visibility=high' => ['sms.gateway.circuit_reset', 'rbac.role.created', 'tenant.state_changed'],   // Doc 03 SEC-03; the company's own start
        'has_reason=1&object_type=customer' => ['customer.blocked'],
        "from={$today}&to={$today}" => ['sms.gateway.circuit_reset', 'customer.blocked', 'rbac.role.created', 'ticket.priority_changed', 'tenant.state_changed'],
        'to=2020-01-01' => [],
    ] as $query => $expected) {
        expect(auditKeys($tenant, $reader, $query))->toBe($expected, $query)
            ->and(auditDoor($tenant, $reader, 'GET', 'audit/entries/count?'.$query)->json('count'))->toBe(count($expected), $query);
    }
    foreach (['from=yesterday', 'actions[]=no.such.key', 'actor=1', 'ip=nowhere', 'from=2026-02-01&to=2026-01-01', 'object_type=x;drop', 'cursor=abc'] as $bad) {
        auditDoor($tenant, $reader, 'GET', 'audit/entries?'.$bad)->assertStatus(422);
    }
});

it('C-07: pages go on from a cursor, without a gap or a repeat, and the count stops at its limit', function (): void {
    $tenant = auditCompany('2026-11-18');
    try {
        auditDays($tenant, ['2026-11-18' => 70, '2026-11-19' => 1000]);
        asTenant($tenant, function () use ($tenant): void {
            activateTenant($tenant);
            [, $reader] = auditReader(tenant: $tenant);
            $seen = [];
            $cursor = '';
            do {
                $page = auditDoor($tenant, $reader, 'GET', 'audit/entries?to=2026-11-18'.$cursor)->assertOk();
                $seen = [...$seen, ...$page->json('entries')];
                $cursor = '&cursor='.$page->json('next');
            } while ($page->json('next') !== null);
            $times = array_column($seen, 'at');
            $sorted = $times;
            rsort($sorted);
            expect($seen)->toHaveCount(70)->and(array_unique(array_column($seen, 'id')))->toHaveCount(70)->and($times)->toBe($sorted)
                ->and(auditDoor($tenant, $reader, 'GET', 'audit/entries/count')->json())->toBe(['count' => 1000, 'capped' => true])
                ->and($page->json('days.2026-11-18.state'))->toBe('pending');
        });
    } finally {
        cleanupTenants([$tenant->identifier()]);
    }
});

it('FR-01/FR-08: an entry says who, for whom, what changed, why and from where, with links to what it names', function (): void {
    [$tenant, $reader] = auditReader(['audit.view', 'customers.view']);
    $sara = User::factory()->create(['name' => 'Sara Fixture']);
    $customerId = enforcedCustomer($tenant->identifier(), '2026-06-01 10:00:00+00');
    DB::table('customers')->where('id', $customerId)->update(['display_name' => 'Abebe Fixture']);
    app(AuditLogger::class)->record('customer.blocked', 'customer', $customerId, AuditActor::Staff, ['reason' => 'fixture: rude', 'old' => ['blocked' => false], 'new' => ['blocked' => true]], actorId: $sara->identifier());

    $entry = auditDoor($tenant, $reader, 'GET', 'audit/entries')->json('entries.0');
    expect($entry)->toMatchArray(['action' => 'customer.blocked', 'phrase' => __('audit_actions')['customer.blocked'], 'module' => 'customer', 'reason' => 'fixture: rude', 'flawed' => false])
        ->and($entry['actor'])->toBe(['type' => 'staff', 'id' => $sara->identifier(), 'label' => 'Sara Fixture'])
        ->and($entry['object'])->toMatchArray(['type' => 'customer', 'id' => $customerId, 'name' => 'Abebe Fixture', 'href' => '/customers/'.$customerId])
        ->and($entry['changes'])->toBe([['field' => 'blocked', 'old' => 'false', 'new' => 'true', 'had_old' => true, 'has_new' => true, 'kept' => null, 'masked' => false]]);

    // The entry itself keeps no name (BR-07): once the person is erased, no screen has it either.
    DB::table('customers')->where('id', $customerId)->update(['erased_at' => DB::raw('now()'), 'display_name' => 'Erased customer']);
    expect(json_encode(auditDoor($tenant, $reader, 'GET', 'audit/entries')->json()))->not->toContain('Abebe')->not->toContain('fixture: rude')->toContain('Erased customer');
});

it('section 8: of a list the entry shows what went and what came, not all of it twice', function (): void {
    [$tenant, $reader] = auditReader();
    auditEntry('rbac.role.updated', ['old' => ['permissions' => ['a.view', 'b.view', 'c.view']], 'new' => ['permissions' => ['a.view', 'c.view', 'd.view']]], entity: 'role');
    expect(auditDoor($tenant, $reader, 'GET', 'audit/entries?module=rbac')->json('entries.0.changes.0'))->toMatchArray(['old' => 'b.view', 'new' => 'd.view', 'kept' => 2]);
});

it('FR-06/BR-03 (Doc 08): an entry about responsible gaming is not there at all without the second permission', function (): void {
    [$tenant, $reader] = auditReader();
    [, $both] = auditReader(['audit.view', 'customers.rg_flag.view'], 'Compliance', $tenant);
    $customer = (string) Str::uuid7();
    $trace = auditEntry('customer.rg_flag.set', ['reason' => 'fixture: asked for a limit'], entityId: $customer, entity: 'customer')->correlation_id;
    auditEntry('customer.blocked', ['reason' => 'fixture: rude'], entityId: $customer, entity: 'customer');

    expect(auditKeys($tenant, $reader, 'object='.$customer))->toBe(['customer.blocked'])
        ->and(auditKeys($tenant, $both, 'object='.$customer))->toBe(['customer.blocked', 'customer.rg_flag.set'])
        ->and(auditDoor($tenant, $reader, 'GET', 'audit/entries/count?object='.$customer)->json('count'))->toBe(1)
        // SEC-06 counts what is hidden, but this one is not even counted.
        ->and(auditDoor($tenant, $reader, 'GET', 'audit/traces/'.$trace)->json('hidden'))->toBe(0)
        ->and(auditDoor($tenant, $both, 'GET', 'audit/traces/'.$trace)->json('entries'))->toHaveCount(2)
        // Nor does the list of actions tell of it.
        ->and(json_encode(auditPage($tenant, $reader, 'audit/log')['modules']))->not->toContain('rg_flag')
        ->and(json_encode(auditPage($tenant, $both, 'audit/log')['modules']))->toContain('rg_flag');
});

it('US-02/SS-02: a trace brings together what one request did across modules, oldest first', function (): void {
    [$tenant, $reader] = auditReader();
    bindTenant($tenant); // one binding is one request
    $trace = auditEntry('automation.rule.updated', ['name' => 'Night rule'], entity: 'automation_rule')->correlation_id;
    auditEntry('ticket.assigned');
    auditEntry('tenant.setting_changed', ['key' => 'business.hours'], entity: 'tenant_setting');
    bindTenant($tenant);
    auditEntry('ticket.assigned');

    expect(array_column(auditDoor($tenant, $reader, 'GET', 'audit/traces/'.$trace)->json('entries'), 'action'))->toBe(['automation.rule.updated', 'ticket.assigned', 'tenant.setting_changed']);
    auditDoor($tenant, $reader, 'GET', 'audit/traces/'.Str::uuid7())->assertNotFound();
});

it('N-01: another company\'s entries, traces and people are not there', function (): void {
    [$tenant, $reader] = auditReader();
    $foreign = createTenant();
    $trace = asTenant($foreign, function (): string {
        User::factory()->create(['name' => 'Foreign Fixture']);

        return auditEntry()->correlation_id;
    });
    bindTenant($tenant);
    expect(auditKeys($tenant, $reader, 'module=ticket'))->toBe([])
        ->and(auditDoor($tenant, $reader, 'GET', 'audit/people?q=Foreign')->json('people'))->toBe([]);
    auditDoor($tenant, $reader, 'GET', 'audit/traces/'.$trace)->assertNotFound();
});

it('SEC-02/FR-06: reading high-visibility entries is counted per person and day', function (): void {
    [$tenant, $reader] = auditReader();
    auditEntry('ticket.assigned');
    auditKeys($tenant, $reader, 'module=ticket');
    expect(DB::table('audit_access_counts')->count())->toBe(0);
    auditEntry('rbac.role.created', entity: 'role');
    auditEntry('rbac.role.deleted', entity: 'role');
    auditKeys($tenant, $reader, 'module=rbac');
    auditKeys($tenant, $reader, 'actions[]=rbac.role.deleted');
    expect(DB::table('audit_access_counts')->sole())->toMatchObject(['user_id' => $reader->identifier(), 'high_entries' => 3, 'requests' => 2]);
});
