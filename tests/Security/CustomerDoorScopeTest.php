<?php

declare(strict_types=1);

use App\Domain\Customers\Access\ScopedCustomer;
use App\Domain\Customers\Identity\LinkIdentity;
use App\Domain\Customers\Merge\CustomerMerge;
use App\Domain\Org\Seeding\OrganizationSeeder;
use App\Jobs\Customers\CustomerExportJob;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Rbac\Scopes\MembershipSource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| Doc 03 FR-03 / T-03 (customers module scope), C-10, Doc 08 SEC-05 — the customer doors BY ID
|--------------------------------------------------------------------------
| One customer is IN the viewer's scope (a ticket assigned to the viewer, in the viewer's
| department); one is OUT (a ticket nobody holds, in another department). For Own, Team, Dept
| and a silent scope the OUT customer answers every door exactly like a customer that does not
| exist, and nothing is written. For All both are served.
*/

const CUSTOMER_DOOR_KEYS = [
    'customers.view', 'customers.notes.view', 'customers.notes.add', 'customers.edit', 'customers.export', 'customers.delete',
    'customers.block', 'customers.identity.link', 'customers.identity.unlink', 'customers.merge', 'customers.rg_flag.view', 'customers.rg_flag.set',
];

/** @return array{tenant: Tenant, viewer: User, in: string, out: string} */
function customerDoorScene(string $level): array
{
    $tenant = createTenant();
    $tenantId = $tenant->identifier();
    app(OrganizationSeeder::class)->seed();
    activateTenant($tenant);
    $mine = (string) DB::table('departments')->where('slug', 'payments')->value('id');
    $other = (string) DB::table('departments')->where('slug', 'deposits')->value('id');

    $role = Role::query()->firstOrCreate(['name' => 'Customer Door '.$level], [
        'color' => 'role-agent', 'permissions' => CUSTOMER_DOOR_KEYS, 'scopes' => $level === 'none' ? [] : ['customers' => $level],
    ]);
    $viewer = User::factory()->create();
    $viewer->forceFill(['role_id' => $role->getKey()])->save();
    app(App\Support\Rbac\CapabilityCacheInvalidator::class)->forgetUser($viewer);

    // The viewer's department and team reach: the one department "payments".
    app()->instance(MembershipSource::class, new class($mine) implements MembershipSource
    {
        public function __construct(private readonly string $department) {}

        public function teamIdsFor(User $user): array
        {
            return [];
        }

        public function departmentIdsFor(User $user): array
        {
            return [$this->department];
        }

        public function teamReachDepartmentIdsFor(User $user): array
        {
            return [$this->department];
        }
    });

    $in = enforcedCustomer($tenantId, '2026-06-01 10:00:00+00');
    inboxTicketRow($tenantId, anotherConversation($tenantId, 'door-in', $in), 'open', ['assignee_id' => $viewer->identifier(), 'department_id' => $mine]);
    $out = enforcedCustomer($tenantId, '2026-06-01 10:05:00+00');
    inboxTicketRow($tenantId, anotherConversation($tenantId, 'door-out', $out), 'open', ['department_id' => $other]);

    return ['tenant' => $tenant, 'viewer' => $viewer, 'in' => $in, 'out' => $out];
}

/** @return array<string, array{0: string, 1: string, 2: array<string, mixed>}> door name => [method, path with {c}, body] */
function customerDoors(): array
{
    $x = (string) Str::uuid7();

    return [
        // READ
        'panel' => ['GET', '{c}/panel', []],
        'panel tickets' => ['GET', '{c}/panel/tickets', []],
        'panel notes' => ['GET', '{c}/panel/notes', []],
        'panel files' => ['GET', '{c}/panel/files', []],
        'panel file url' => ['GET', "{c}/panel/files/{$x}/url?index=0", []],
        'betting fields card' => ['GET', '{c}/panel/betting-fields', []],
        'rg flag show' => ['GET', '{c}/rg-flag', []],
        'export download' => ['GET', "{c}/export/{$x}", []],
        'unmerge preview' => ['GET', "{c}/unmerge/{$x}", []],
        'unlink preview' => ['GET', "{c}/identities/{$x}/unlink-preview", []],
        'merge preview' => ['POST', '{c}/merge-preview', ['merged_id' => $x]],
        // WRITE
        'fields update' => ['PATCH', '{c}/fields', ['values' => []]],
        'profile update' => ['PATCH', '{c}/profile', ['display_name' => 'Changed By A Stranger']],
        'profile apply detected' => ['POST', '{c}/profile/apply-detected', ['field' => 'language']],
        'note add' => ['POST', '{c}/notes', ['body' => 'a note that must not be written']],
        'export request' => ['POST', '{c}/export', []],
        'erasure request' => ['POST', '{c}/erasure', ['reason' => 'a reason that must not be recorded']],
        'block' => ['POST', '{c}/block', ['reason' => 'a reason that must not be recorded']],
        'unblock' => ['POST', '{c}/unblock', ['reason' => 'a reason that must not be recorded']],
        'identity link' => ['POST', '{c}/identities', ['type' => 'email', 'value' => 'fixture-stranger@example.test']],
        'identity unlink' => ['POST', "{c}/identities/{$x}/unlink", ['reason' => 'must not happen', 'confirm' => 'UNLINK']],
        'merge' => ['POST', '{c}/merge', ['merged_id' => $x, 'reason' => 'must not happen', 'confirm' => 'MERGE']],
        'unmerge' => ['POST', "{c}/unmerge/{$x}", ['reason' => 'must not happen']],
        'rg flag set' => ['POST', '{c}/rg-flag', ['reason' => 'a reason that must not be recorded']],
        'rg flag clear' => ['POST', '{c}/rg-flag/clear', ['reason' => 'a reason that must not be recorded']],
    ];
}

function customerDoorCall(array $s, string $method, string $path, array $body, string $customerId): Illuminate\Testing\TestResponse
{
    $response = test()->actingAs($s['viewer'], 'staff')->json($method, 'https://localhost/api/staff/customers/'.str_replace('{c}', $customerId, $path), $body);
    bindTenant($s['tenant']);

    return $response;
}

/** @return array<string, mixed> the problem body without the per-request parts */
function customerDoorBody(Illuminate\Testing\TestResponse $response, string $customerId): array
{
    // The problem-details members (C-04). The debug stack trace of the test environment is not part of the answer.
    $body = array_intersect_key((array) $response->json(), array_flip(['type', 'title', 'status', 'code', 'detail', 'errors', 'message']));

    return (array) json_decode(str_replace($customerId, '{id}', (string) json_encode($body)), true);
}

/** @return array<string, mixed> everything a door could have written for this customer */
function customerDoorWrites(string $customerId): array
{
    return [
        'row' => (array) DB::table('customers')->where('id', $customerId)->first(),
        'notes' => DB::table('customer_notes')->where('customer_id', $customerId)->count(),
        'identities' => DB::table('customer_identities')->where('customer_id', $customerId)->count(),
        'audit' => DB::table('audit_log')->where('entity_id', $customerId)->count(),
    ];
}

it('a customer OUTSIDE the scope answers every door exactly like a customer that does not exist, and nothing is written', function (string $level) {
    $s = customerDoorScene($level);
    $unknown = (string) Str::uuid7();
    $before = customerDoorWrites($s['out']);
    Log::spy();

    $different = [];
    foreach (customerDoors() as $name => [$method, $path, $body]) {
        $refused = customerDoorCall($s, $method, $path, $body, $s['out']);
        $missing = customerDoorCall($s, $method, $path, $body, $unknown);
        if ($refused->status() !== 404 || $missing->status() !== 404 || customerDoorBody($refused, $s['out']) !== customerDoorBody($missing, $unknown)) {
            $different[] = sprintf('%s (%d vs %d)', $name, $refused->status(), $missing->status());
        }
    }

    expect($different)->toBe([], "doors that tell an out-of-scope customer from a missing one, scope {$level}");
    expect(customerDoorWrites($s['out']))->toBe($before, 'a door wrote to a customer outside the scope');
    // The page door too (Inertia): the same 404.
    test()->actingAs($s['viewer'], 'staff')->get('https://localhost/customers/'.$s['out'])->assertStatus(404);
    bindTenant($s['tenant']);
    // C-10: one line of the security metric for each refused answer, never two (NotFoundCounter writes it).
    Log::shouldHaveReceived('info')->withArgs(static fn (string $message, array $context = []): bool => ($context['metric'] ?? null) === 'security.cross_tenant_probe')
        ->times(2 * count(customerDoors()) + 1);
})->with(['Own', 'Team', 'Dept', 'none']);

it('a customer INSIDE the scope is served — the panel opens and a note is written', function (string $level) {
    $s = customerDoorScene($level);

    customerDoorCall($s, 'GET', '{c}/panel', [], $s['in'])->assertOk();
    customerDoorCall($s, 'GET', '{c}/panel/tickets', [], $s['in'])->assertOk();
    customerDoorCall($s, 'POST', '{c}/notes', ['body' => 'a note from somebody who may write it'], $s['in'])->assertSuccessful();
    expect(DB::table('customer_notes')->where('customer_id', $s['in'])->count())->toBe(1);
})->with(['Own', 'Team', 'Dept', 'All']);

it('scope All: both customers are served', function () {
    $s = customerDoorScene('All');

    foreach ([$s['in'], $s['out']] as $customerId) {
        customerDoorCall($s, 'GET', '{c}/panel', [], $customerId)->assertOk();
        customerDoorCall($s, 'GET', '{c}/rg-flag', [], $customerId)->assertOk();
    }
});

it('ids in the request BODY go through the resolver too: merging an in-scope customer with one outside the scope is the same 404 as an unknown id, and nothing moves', function () {
    $s = customerDoorScene('Own');
    $before = customerDoorWrites($s['out']);

    foreach (['merge-preview' => [], 'merge' => ['reason' => 'must not happen', 'confirm' => 'MERGE']] as $door => $extra) {
        $refused = customerDoorCall($s, 'POST', '{c}/'.$door, ['merged_id' => $s['out']] + $extra, $s['in']);
        $unknown = (string) Str::uuid7();
        $missing = customerDoorCall($s, 'POST', '{c}/'.$door, ['merged_id' => $unknown] + $extra, $s['in']);
        expect($refused->status())->toBe(404)->and($missing->status())->toBe(404)
            ->and(customerDoorBody($refused, $s['out']))->toBe(customerDoorBody($missing, $unknown));
    }
    expect(customerDoorWrites($s['out']))->toBe($before)
        ->and(DB::table('customers')->where('id', $s['out'])->value('merged_into_id'))->toBeNull();
});

it('a merged customer is in scope when its SURVIVOR is; the unmerge snapshot must belong to the customer in the address', function () {
    $s = customerDoorScene('Own');
    $tenantId = $s['tenant']->identifier();
    $admin = grantAllPermissions(User::factory()->create());
    $merged = enforcedCustomer($tenantId, '2026-06-01 11:00:00+00');
    inboxTicketRow($tenantId, anotherConversation($tenantId, 'door-merged', $merged), 'closed');
    expect(app(ScopedCustomer::class)->visible($s['viewer'], $merged))->toBeFalse('precondition: before the merge the viewer has no link to this customer');

    $snapshotId = app(CustomerMerge::class)->execute($s['in'], $merged, [], 'fixture merge', $admin->identifier());

    expect(app(ScopedCustomer::class)->visible($s['viewer'], $merged))->toBeTrue('the old address of a merged customer died for a viewer who may see the survivor (BR-05)');
    customerDoorCall($s, 'GET', "{c}/unmerge/{$snapshotId}", [], $s['in'])->assertOk();
    // Another in-scope customer + this snapshot: the neutral miss, never a server error.
    $third = enforcedCustomer($tenantId, '2026-06-01 11:30:00+00');
    inboxTicketRow($tenantId, anotherConversation($tenantId, 'door-third', $third), 'open', ['assignee_id' => $s['viewer']->identifier()]);
    customerDoorCall($s, 'GET', "{c}/unmerge/{$snapshotId}", [], $third)->assertStatus(404);
    customerDoorCall($s, 'POST', "{c}/unmerge/{$snapshotId}", ['reason' => 'must not happen'], $third)->assertStatus(404);
    customerDoorCall($s, 'GET', '{c}/unmerge/'.(string) Str::uuid7(), [], $s['in'])->assertStatus(404);
    expect(DB::table('customers')->where('id', $merged)->value('merged_into_id'))->toBe($s['in']);
});

it('a customer merged TWICE: the first address answers for the last survivor, for a viewer who may see that one only', function () {
    $s = customerDoorScene('Own');
    $tenantId = $s['tenant']->identifier();
    $admin = grantAllPermissions(User::factory()->create());
    $first = enforcedCustomer($tenantId, '2026-06-01 11:00:00+00');
    $second = enforcedCustomer($tenantId, '2026-06-01 11:10:00+00');

    app(CustomerMerge::class)->execute($second, $first, [], 'fixture merge one', $admin->identifier());
    expect(app(ScopedCustomer::class)->visible($s['viewer'], $first))->toBeFalse('precondition: the viewer has no link to the middle customer');
    app(CustomerMerge::class)->execute($s['in'], $second, [], 'fixture merge two', $admin->identifier());

    expect(DB::table('customers')->where('id', $first)->value('merged_into_id'))->toBe($second, 'precondition: two steps, not one')
        ->and(app(ScopedCustomer::class)->visible($s['viewer'], $first))->toBeTrue('the first address died after the second merge (BR-05)')
        ->and(app(ScopedCustomer::class)->visible($s['viewer'], $second))->toBeTrue();
    customerDoorCall($s, 'GET', '{c}/panel', [], $first)->assertOk();
});

it('the export of a merged customer that the door accepts ends with a file; for a customer outside the scope there is none', function () {
    $s = customerDoorScene('Own');
    $tenantId = $s['tenant']->identifier();
    $admin = grantAllPermissions(User::factory()->create());
    $merged = enforcedCustomer($tenantId, '2026-06-01 11:00:00+00');
    app(CustomerMerge::class)->execute($s['in'], $merged, [], 'fixture merge', $admin->identifier());

    Illuminate\Support\Facades\Queue::fake([CustomerExportJob::class]);
    $exportId = (string) customerDoorCall($s, 'POST', '{c}/export', [], $merged)->assertStatus(202)->json('export_id');
    (new CustomerExportJob($tenantId, $exportId, $merged, $s['viewer']->identifier()))->handle();
    bindTenant($s['tenant']);
    customerDoorCall($s, 'GET', "{c}/export/{$exportId}", [], $merged)->assertOk();

    $refusedId = (string) Str::uuid7();
    (new CustomerExportJob($tenantId, $refusedId, $s['out'], $s['viewer']->identifier()))->handle();
    bindTenant($s['tenant']);
    expect(Illuminate\Support\Facades\Storage::disk((string) config('media.disk'))->exists(CustomerExportJob::storageKey($tenantId, $refusedId)))->toBeFalse()
        ->and(DB::table('audit_log')->where('action_key', 'customer.exported')->where('entity_id', $s['out'])->count())->toBe(0);
});

it('a customer with NO ticket is visible to scope All only', function () {
    $s = customerDoorScene('Dept');
    $lonely = enforcedCustomer($s['tenant']->identifier(), '2026-06-01 12:00:00+00');
    $all = grantAllPermissions(User::factory()->create());

    expect(app(ScopedCustomer::class)->visible($s['viewer'], $lonely))->toBeFalse()
        ->and(app(ScopedCustomer::class)->visible($all, $lonely))->toBeTrue();
});

it('the export download belongs to the person who asked for it, for that customer', function () {
    $s = customerDoorScene('All');
    $exportId = (string) customerDoorCall($s, 'POST', '{c}/export', [], $s['in'])->assertStatus(202)->json('export_id');
    (new CustomerExportJob($s['tenant']->identifier(), $exportId, $s['in'], $s['viewer']->identifier()))->handle();
    bindTenant($s['tenant']);

    customerDoorCall($s, 'GET', "{c}/export/{$exportId}", [], $s['in'])->assertOk();
    // The same id with ANOTHER customer in the address: the neutral miss.
    customerDoorCall($s, 'GET', "{c}/export/{$exportId}", [], $s['out'])->assertStatus(404);
    // ANOTHER person with the export right and scope All: the neutral miss.
    $otherPerson = User::factory()->create();
    $otherPerson->forceFill(['role_id' => $s['viewer']->role_id])->save();
    app(App\Support\Rbac\CapabilityCacheInvalidator::class)->forgetUser($otherPerson);
    $asOther = ['viewer' => $otherPerson] + $s;
    $refused = customerDoorCall($asOther, 'GET', "{c}/export/{$exportId}", [], $s['in']);
    $missing = customerDoorCall($asOther, 'GET', "{c}/export/{$exportId}", [], $unknown = (string) Str::uuid7());
    expect($refused->status())->toBe(404)->and(customerDoorBody($refused, $s['in']))->toBe(customerDoorBody($missing, $unknown));
});

it('identity link conflict: the link to the other customer is given only to a viewer who may open that customer', function (string $level, bool $named) {
    $s = customerDoorScene($level);
    $admin = grantAllPermissions(User::factory()->create());
    app(LinkIdentity::class)->link($s['out'], 'email', 'fixture-taken@example.test', $admin->identifier(), 'ET');

    $conflict = customerDoorCall($s, 'POST', '{c}/identities', ['type' => 'email', 'value' => 'fixture-taken@example.test'], $s['in']);

    $conflict->assertStatus(409);
    expect($conflict->json('existing_customer_id'))->toBe($named ? $s['out'] : null)
        ->and($conflict->json('merge_offer'))->toBe($named)
        ->and(str_contains((string) $conflict->getContent(), $s['out']))->toBe($named);
})->with([['Own', false], ['All', true]]);

it('tab badge door: a conversation whose customer is outside the scope answers like a conversation that does not exist; scope All gets the customer and the dot', function () {
    $s = customerDoorScene('Own');
    DB::table('customers')->where('id', $s['out'])->update(['rg_flag' => true, 'rg_flag_set_at' => '2026-06-01 12:00:00+00', 'rg_flag_reason' => 'fixture']);
    $conversationId = (string) DB::table('conversations')->where('customer_id', $s['out'])->value('id');
    $url = 'https://localhost/api/staff/customers/tab-badge?conversation_id=';

    $refused = test()->actingAs($s['viewer'], 'staff')->getJson($url.$conversationId);
    bindTenant($s['tenant']);
    $missing = test()->actingAs($s['viewer'], 'staff')->getJson($url.(string) Str::uuid7());
    bindTenant($s['tenant']);
    expect($refused->json())->toBe(['customer' => false, 'customer_id' => null])->and($refused->json())->toBe($missing->json());

    $all = User::factory()->create();
    $role = Role::query()->firstOrCreate(['name' => 'Customer Door Badge All'], ['color' => 'role-agent', 'permissions' => CUSTOMER_DOOR_KEYS, 'scopes' => ['customers' => 'All']]);
    $all->forceFill(['role_id' => $role->getKey()])->save();
    app(App\Support\Rbac\CapabilityCacheInvalidator::class)->forgetUser($all);
    $served = test()->actingAs($all, 'staff')->getJson($url.$conversationId);
    bindTenant($s['tenant']);
    expect($served->json())->toBe(['customer' => true, 'customer_id' => $s['out']]);
});

it('clearing the RG flag: a person WITHOUT the view key gets one and the same answer with and without a flag; a person with it is told', function () {
    $s = customerDoorScene('All');
    DB::table('customers')->where('id', $s['in'])->update(['rg_flag' => true, 'rg_flag_set_at' => '2026-06-01 12:00:00+00', 'rg_flag_reason' => 'fixture']);
    $blind = User::factory()->create();
    $role = Role::query()->firstOrCreate(['name' => 'Customer Door Set Only'], [
        'color' => 'role-agent', 'permissions' => array_values(array_diff(CUSTOMER_DOOR_KEYS, ['customers.rg_flag.view'])), 'scopes' => ['customers' => 'All'],
    ]);
    $blind->forceFill(['role_id' => $role->getKey()])->save();
    app(App\Support\Rbac\CapabilityCacheInvalidator::class)->forgetUser($blind);
    $asBlind = ['viewer' => $blind] + $s;
    $body = ['reason' => 'a fixture reason for the clear'];

    $withFlag = customerDoorCall($asBlind, 'POST', '{c}/rg-flag/clear', $body, $s['in']);
    $withoutFlag = customerDoorCall($asBlind, 'POST', '{c}/rg-flag/clear', $body, $s['out']);

    expect($withFlag->status())->toBe(200)->and($withoutFlag->status())->toBe(200)
        ->and($withFlag->getContent())->toBe($withoutFlag->getContent())
        ->and((bool) DB::table('customers')->where('id', $s['in'])->value('rg_flag'))->toBeFalse('the clear itself still happens');

    // The person WITH the view key is told what happened, as before.
    DB::table('customers')->where('id', $s['in'])->update(['rg_flag' => true, 'rg_flag_set_at' => '2026-06-01 12:00:00+00', 'rg_flag_reason' => 'fixture']);
    expect(customerDoorCall($s, 'POST', '{c}/rg-flag/clear', $body, $s['in'])->json('cleared'))->toBeTrue()
        ->and(customerDoorCall($s, 'POST', '{c}/rg-flag/clear', $body, $s['out'])->json('cleared'))->toBeFalse();
});
