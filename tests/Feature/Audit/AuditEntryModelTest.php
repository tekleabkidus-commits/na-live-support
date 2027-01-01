<?php

declare(strict_types=1);

use App\Jobs\Audit\SecurityFeed;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Audit\AuditOrigin;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

require_once __DIR__.'/AuditSupport.php';

/*
| Doc 17 FR-01, FR-02, BR-05, BR-07, EC-09, AC-09: what one entry holds, and who it names.
*/

it('FR-01: an entry holds the actor, the object, the related objects, old and new, the reason, the class and the trace', function (): void {
    [$tenant, , $ticket] = ticketFixture();
    $sara = User('Sara Fixture');
    $department = departmentFixture('Payments Fixture');

    $entry = auditEntry('ticket.transferred', [
        'ticket_id' => $ticket->identifier(), 'old_department_id' => (string) Str::uuid7(), 'new_department_id' => $department, 'assignee_retained' => false, 'reason' => 'Wrong team',
    ], $sara, $ticket->identifier());

    expect($entry)->toMatchObject([
        'tenant_id' => $tenant->identifier(), 'module' => 'ticket', 'visibility' => 'standard', 'actor_type' => 'staff', 'actor_id' => $sara->identifier(), 'actor_label' => 'Sara Fixture',
        'object_label' => '#'.$ticket->number, 'reason' => 'Wrong team', 'corrects' => null, 'schema_violation' => false,
    ])
        ->and(json_decode($entry->new, true))->toMatchArray(['department_id' => $department])
        ->and(array_column(json_decode($entry->secondary_objects, true), 'type', 'id'))->toMatchArray([$department => 'department'])
        ->and($entry->correlation_id)->not->toBeNull();
});

it('FR-01: a staff request leaves its IP and browser, a customer\'s does not', function (): void {
    $tenant = createTenant();
    bindTenant($tenant);
    Route::get('/audit-fixture/{who}', function (string $who): string {
        app(AuditLogger::class)->record('conversation.message_edited', 'message', null, AuditActor::from($who), ['conversation_id' => 'x', 'message_id' => 'x']);

        return 'ok';
    });
    foreach (['staff', 'customer'] as $who) {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->withHeader('User-Agent', 'Fixture Browser/1')->get('/audit-fixture/'.$who)->assertOk();
    }
    expect(DB::table('audit_log')->where('actor_type', 'staff')->first(['ip', 'user_agent']))->toMatchObject(['ip' => '203.0.113.9', 'user_agent' => 'Fixture Browser/1'])
        ->and(DB::table('audit_log')->where('actor_type', 'customer')->first(['ip', 'user_agent']))->toMatchObject(['ip' => null, 'user_agent' => null]);
});

it('FR-02: a browser name that is not valid text cannot stop the action or its entry', function (): void {
    bindTenant(createTenant());
    Route::get('/audit-fixture', static fn (): string => app(AuditLogger::class)->record('auth.logout', 'user', null, AuditActor::Staff, array_fill_keys(auditCoverage('auth.logout')['required_fields'], 'x')));
    $id = $this->withHeader('User-Agent', "Broken\xC3\x28 Browser")->get('/audit-fixture')->assertOk()->getContent();
    expect(DB::table('audit_log')->where('id', $id)->value('user_agent'))->toContain('Broken')->toContain('Browser');
});

it('FR-15: nothing that a customer\'s own request causes keeps their address, also when the system is the actor', function (): void {
    bindTenant(createTenant());
    $door = static fn (): string => app(AuditLogger::class)->record('conversation.message_parked', 'message', null, AuditActor::System, array_fill_keys(auditCoverage('conversation.message_parked')['required_fields'], 'x'));
    foreach (['api/widget/audit-fixture', 'api/webhooks/audit-fixture', 'audit-fixture'] as $uri) {
        Route::get($uri, $door);
        $ips[$uri] = DB::table('audit_log')->where('id', $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->get('/'.$uri)->assertOk()->getContent())->value('ip');
    }
    expect($ips)->toBe(['api/widget/audit-fixture' => null, 'api/webhooks/audit-fixture' => null, 'audit-fixture' => '203.0.113.9']);
});

it('BR-07: a later rename does not change what the entry says', function (): void {
    bindTenant(createTenant());
    $sara = User('Sara Before');
    $entry = auditEntry('auth.logout', ['ip' => '203.0.113.9'], $sara, $sara->identifier(), 'user');
    DB::table('users')->where('id', $sara->identifier())->update(['name' => 'Sara After']);

    expect(DB::table('audit_log')->where('id', $entry->id)->first(['actor_label', 'object_label']))->toMatchObject(['actor_label' => 'Sara Before', 'object_label' => 'Sara Before']);
});

it('BR-07: a customer is a number in the log, never a name that could not be erased later', function (): void {
    $tenant = createTenant();
    bindTenant($tenant);
    $customer = enforcedCustomer($tenant->identifier(), '2026-11-01 08:00:00+00');
    DB::table('customers')->where('id', $customer)->update(['display_name' => 'Abebe Fixture']);

    expect(auditEntry('customer.blocked', ['reason' => 'fixture'], User('x'), $customer, 'customer')->object_label)->toBe('C-'.strtoupper(substr($customer, -8)));
});

it('BR-05/Doc 03 SEC-06: what a queued job does for Sara is "the system, for Sara"; a sync job is part of the request', function (): void {
    bindTenant(createTenant());
    $sara = User('Sara Fixture');
    $job = Mockery::mock(Job::class, ['payload' => []])->shouldIgnoreMissing();
    event(new JobProcessing('redis', $job));
    $inJob = auditEntry(by: $sara);
    event(new JobAttempted('redis', $job));
    event(new JobProcessing('sync', $job));
    $sync = auditEntry(by: $sara);
    event(new JobAttempted('sync', $job));

    expect($inJob)->toMatchObject(['actor_type' => 'system', 'actor_id' => null, 'on_behalf_of_type' => 'staff', 'on_behalf_of_id' => $sara->identifier(), 'on_behalf_of_label' => 'Sara Fixture'])
        ->and($sync)->toMatchObject(['actor_type' => 'staff', 'actor_id' => $sara->identifier(), 'on_behalf_of_id' => null])
        ->and(AuditOrigin::inJob())->toBeFalse();

    $told = AuditOrigin::actingFor($sara->identifier(), null, fn () => auditEntry());
    expect($told)->toMatchObject(['actor_type' => 'system', 'on_behalf_of_id' => $sara->identifier(), 'on_behalf_of_label' => 'Sara Fixture'])
        ->and(AuditOrigin::onBehalfOf())->toBeNull();
});

it('BR-05/Doc 02 BR-03: a machine token is named by its service account', function (): void {
    bindTenant(createTenant());
    $robot = User('Reporting robot');
    DB::table('users')->where('id', $robot->identifier())->update(['service_account_at' => now()]);

    expect(auditEntry(by: $robot))->toMatchObject(['actor_type' => 'api_key', 'actor_id' => $robot->identifier(), 'actor_label' => 'Reporting robot']);
});

it('EC-09/AC-09: a bad entry stops development and tests; in production it is written, flagged, high, with an alert', function (Closure $write, string $problem): void {
    bindTenant(createTenant());
    expect($write)->toThrow(InvalidArgumentException::class, $problem);

    Log::spy();
    app()['env'] = 'production';
    try {
        $id = $write();
    } finally {
        app()['env'] = 'testing';
    }
    expect(DB::table('audit_log')->where('id', $id)->first(['schema_violation', 'visibility']))->toMatchObject(['schema_violation' => true, 'visibility' => 'high']);
    Log::shouldHaveReceived('critical')->withArgs(fn (string $m, array $c): bool => $c['metric'] === 'audit.schema_violation' && $c['audit_id'] === $id)->once();
})->with([
    'a missing reason' => [fn () => app(AuditLogger::class)->record('ticket.escalated', 'ticket', null, AuditActor::System, ['path' => 'x']), 'missing required payload field'],
    'an unknown action' => [fn () => app(AuditLogger::class)->record('nobody.knows_this', 'ticket', null, AuditActor::System, []), 'not registered'],
    'a wrong actor' => [fn () => app(AuditLogger::class)->record('customer.rg_flag.cleared', 'customer', null, AuditActor::Customer, ['reason' => 'x', 'source' => 'x']), 'actor type'],
]);

it('BR-06: a module can raise an entry, a security setting raises itself, and nothing can lower one', function (): void {
    bindTenant(createTenant());
    $setting = fn (string $key): object => auditEntry('tenant.setting_changed', ['key' => $key, 'old_value' => 1, 'new_value' => 2], entity: 'tenant_setting');

    expect(auditEntry(high: true)->visibility)->toBe('high')->and(auditEntry()->visibility)->toBe('standard')
        ->and($setting('auth.password.min_length')->visibility)->toBe('high')->and($setting('tickets.reopen.days')->visibility)->toBe('standard')
        ->and(auditEntry('ai.killswitch.changed', ['surface' => 'x', 'reason' => 'x', 'old' => [], 'new' => []], User('x'), entity: 'ai_kill_switch', high: false)->visibility)->toBe('high');
});

it('FR-05/EC-11: a high entry reaches the security feed through the outbox, with ids only', function (): void {
    $tenant = auditCompany(now('UTC')->toDateString());
    try {
        asTenant($tenant, function (): void {
            auditEntry();
            auditEntry('audit.hold.created', ['scope' => 'tenant', 'reason' => 'Fixture secret reason'], User('Hold Fixture'), entity: 'audit_hold');
        });
        commitFixtures();
        expect(auditTable($tenant, 'outbox')->where('name', 'audit.high_visibility_recorded')->count())->toBe(0); // written, not told yet
        advanceChain($tenant, now('UTC')->toDateString());

        $events = auditTable($tenant, 'outbox')->where('name', 'audit.high_visibility_recorded')->get();
        expect($events)->toHaveCount(1)->and($events[0]->payload)->not->toContain('secret');

        Log::spy();
        DB::connection('pgsql_platform')->table('events')->insert(['id' => $events[0]->event_id, 'tenant_id' => $events[0]->tenant_id, 'name' => $events[0]->name, 'schema_version' => 1, 'payload' => $events[0]->payload, 'occurred_at' => now()]);
        asTenant($tenant, fn () => (new SecurityFeed($events[0]->event_id))->handle());
        Log::shouldHaveReceived('notice')->withArgs(fn (string $m, array $c): bool => $c['metric'] === 'security.audit_high' && $c['action_key'] === 'audit.hold.created' && ! str_contains((string) json_encode($c), 'secret'))->once();
    } finally {
        cleanupTenants([$tenant->identifier()]);
    }
});

function User(string $name): App\Models\User
{
    return App\Models\User::factory()->create(['name' => $name]);
}
