<?php

declare(strict_types=1);

use App\Domain\Auth\Disable\UserDisabler;
use App\Domain\Org\Membership\DepartmentAccess;
use App\Domain\Org\Structure\QueueWriter;
use App\Domain\Org\Structure\TeamWriter;
use App\Domain\Rbac\RoleAdministration;
use App\Domain\Routing\Temporary\PullIn;
use App\Events\Realtime\AccessChanged;
use App\Jobs\Realtime\CloseLiveConnections;
use App\Models\Role;
use App\Models\User;
use App\Support\Auth\Sessions\SessionRegistry;
use App\Support\Rbac\CapabilityCacheInvalidator;
use App\Support\Rbac\CapabilityMapProvider;
use App\Support\Realtime\LiveConnectionNotClosed;
use App\Support\Realtime\LiveConnections;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

/*
|--------------------------------------------------------------------------
| Doc 07 SEC-01 / Doc 03 FR-07 / Doc 02 FR-12 — rights end on an OPEN connection too
|--------------------------------------------------------------------------
|
| A socket is authorized once. These tests hold the rest: the order (save, forget the
| cached rights, only then close), the second signal to the page, the retry that is
| recorded, and that every door which takes rights away reaches this code. The real
| WebSocket server is in LiveConnectionSocketTest and inbox-realtime.spec.ts.
*/

/** @return array{0: User, 1: Role} */
function connectedStaff(string $roleName = 'Fixture Live Role'): array
{
    $role = Role::query()->firstOrCreate(['name' => $roleName], [
        'color' => 'role-agent',
        'permissions' => ['tickets.view', 'conversations.view'],
        'scopes' => ['tickets' => 'All', 'conversations' => 'All'],
    ]);
    $user = User::factory()->create();
    $user->forceFill(['role_id' => $role->getKey()])->save();
    app(CapabilityCacheInvalidator::class)->clear($user->identifier());

    return [$user, $role];
}

/** The people the pushed close jobs are about. */
function peopleToClose(): array
{
    return Queue::pushed(CloseLiveConnections::class)
        ->flatMap(fn (CloseLiveConnections $job): array => $job->userIds)->unique()->sort()->values()->all();
}

/** Run the job the way a worker does, in the tenant bound now. */
function runClose(CloseLiveConnections $job): void
{
    $job->handle(app(TenantContext::class), app(CapabilityCacheInvalidator::class), app(LiveConnections::class));
}

it('ORDER: the change is saved, then the cached rights are forgotten, the page is told, and only then is the connection closed', function (): void {
    createTenant();
    [$user, $role] = connectedStaff();
    $maps = app(CapabilityMapProvider::class);
    expect($maps->mapFor($user)->allows('tickets.view'))->toBeTrue();

    Event::fake([AccessChanged::class]);
    Queue::fake();
    $actor = grantAllPermissions(User::factory()->create());
    app(RoleAdministration::class)->update($actor, $role, ['name' => $role->name, 'description' => null, 'color' => $role->color, 'permissions' => ['conversations.view'], 'scopes' => $role->scopes], (int) $role->fresh()->version);

    // Only queued: nothing was closed inside the transaction.
    Event::assertNotDispatched(AccessChanged::class);
    /** @var CloseLiveConnections $job */
    $job = Queue::pushed(CloseLiveConnections::class)->sole(fn (CloseLiveConnections $j): bool => in_array($user->identifier(), $j->userIds, true));
    expect($job->queue)->toBe('broadcasts');

    // A request that was reading during the change cached the OLD rights again.
    $old = Role::query()->findOrFail($role->getKey());
    DB::table('roles')->where('id', $role->getKey())->update(['permissions' => json_encode(['tickets.view'])]);
    expect($maps->mapFor($user)->allows('tickets.view'))->toBeTrue();
    DB::table('roles')->where('id', $role->getKey())->update(['permissions' => json_encode($old->permissions)]);

    $seenAtClose = null;
    Http::fake(function (Request $request) use (&$seenAtClose, $maps, $user) {
        Event::assertDispatched(AccessChanged::class, fn (AccessChanged $p): bool => $p->broadcastOn()->name === sprintf('private-tenant.%s.user.%s', $user->tenantId(), $user->identifier())
            && $p->broadcastWith() === ['v' => 1]);
        // What a page that reconnects right now would be authorized with.
        $seenAtClose = $maps->mapFor($user->fresh())->allows('tickets.view');

        return Http::response('{}');
    });
    runClose($job);

    expect($seenAtClose)->toBeFalse('the connection was closed while the old rights were still cached');
    Http::assertSent(fn (Request $r): bool => $r->method() === 'POST' && str_contains($r->url(), '/users/'.$user->identifier().'/terminate_connections'));
});

it('RETRY: a refused close is recorded and tried again for that person only, and the last failure fails the job', function (): void {
    createTenant();
    [$bad] = connectedStaff();
    [$good] = connectedStaff();
    Event::fake([AccessChanged::class]);
    Http::fake(fn (Request $r) => Http::response('{}', str_contains($r->url(), $bad->identifier()) ? 500 : 200));

    $attempt = 1;
    $people = [$bad->identifier(), $good->identifier()];
    foreach (CloseLiveConnections::BACKOFF as $delay) {
        Queue::fake();
        Log::shouldReceive('warning')->once()->withArgs(fn (string $m, array $c): bool => $c['metric'] === 'realtime.close_failed'
            && $c['user_ids'] === [$bad->identifier()] && $c['error'] === 'HTTP 500');
        runClose(new CloseLiveConnections($people, $attempt));
        /** @var CloseLiveConnections $next */
        $next = Queue::pushed(CloseLiveConnections::class)->sole();
        expect($next->userIds)->toBe([$bad->identifier()], 'somebody who was already closed is cut again')
            ->and($next->attempt)->toBe(++$attempt)
            ->and($next->delay)->toBe($delay);
        $people = $next->userIds;
    }

    Queue::fake();
    Log::shouldReceive('error')->once()->withArgs(fn (string $m, array $c): bool => $c['metric'] === 'realtime.close_gave_up');
    $last = (new CloseLiveConnections($people, $attempt))->withFakeQueueInteractions();
    runClose($last);
    $last->assertFailedWith(LiveConnectionNotClosed::class);
    Queue::assertNotPushed(CloseLiveConnections::class);
});

it('a WebSocket server that does not answer is a failure too, never silence', function (): void {
    createTenant();
    [$user] = connectedStaff();
    Http::fake(fn () => Http::failedConnection('connection refused'));

    expect(app(LiveConnections::class)->close([$user->identifier()]))->toHaveKey($user->identifier());
});

it('a role with many people is handled by the queue, in groups', function (): void {
    createTenant();
    [$first, $role] = connectedStaff();
    $ids = [$first->identifier()];
    for ($i = 0; $i < LiveConnections::PER_JOB; $i++) {
        $ids[] = connectedStaff()[0]->identifier();
    }
    Queue::fake();
    Http::preventStrayRequests();

    app(CapabilityCacheInvalidator::class)->forgetRoleMembers($role);

    sort($ids);
    Queue::assertPushed(CloseLiveConnections::class, 2);
    expect(peopleToClose())->toBe($ids);
});

it('every door that changes what a person may see closes their connection', function (string $door): void {
    createTenant();
    [$user] = connectedStaff();
    $actor = grantAllPermissions(User::factory()->create());
    $actorId = $actor->identifier();
    $department = departmentFixture('Live Department');
    $queue = (string) DB::table('departments')->where('id', $department)->value('default_queue_id');
    $teams = app(TeamWriter::class);
    $queues = app(QueueWriter::class);
    $access = app(DepartmentAccess::class);
    $team = $teams->create('Live Team', $actorId);
    $id = $user->identifier();

    $before = match ($door) {
        'team left', 'team deleted', 'queue gets team', 'queue loses team' => fn () => $teams->addMember($team, $id, $actorId),
        'queue left' => fn () => $queues->addMember($queue, $id, $actorId),
        'department revoked' => fn () => $access->grant($id, $department, $actorId),
        'pull-in ended' => fn () => app(PullIn::class)->create($actor, $queue, $id, CarbonImmutable::parse('2099-01-01T00:00:00Z'), 'evening help'),
        default => fn () => null,
    };
    $before();
    if ($door === 'queue loses team') {
        $queues->addTeam($queue, $team, $actorId);
    }

    Queue::fake();
    match ($door) {
        'role assigned' => app(RoleAdministration::class)->assignRole($actor, $user, Role::query()->create(['name' => 'Fixture Other Role', 'color' => 'role-agent', 'permissions' => ['tickets.view'], 'scopes' => ['tickets' => 'Own']])),
        'team joined' => $teams->addMember($team, $id, $actorId),
        'team left' => $teams->removeMember($team, $id, $actorId),
        'team deleted' => $teams->delete($team, $actorId),
        'queue joined' => $queues->addMember($queue, $id, $actorId),
        'queue left' => $queues->removeMember($queue, $id, $actorId),
        'queue gets team' => $queues->addTeam($queue, $team, $actorId),
        'queue loses team' => $queues->removeTeam($queue, $team, $actorId),
        'department granted' => $access->grant($id, $department, $actorId),
        'department revoked' => $access->revoke($id, $department, $actorId),
        'pull-in started' => app(PullIn::class)->create($actor, $queue, $id, CarbonImmutable::parse('2099-01-01T00:00:00Z'), 'evening help'),
        'pull-in ended' => app(PullIn::class)->end($actor, $queue, $id),
    };

    expect(peopleToClose())->toContain($id);
})->with([
    'role assigned', 'team joined', 'team left', 'team deleted', 'queue joined', 'queue left', 'queue gets team',
    'queue loses team', 'department granted', 'department revoked', 'pull-in started', 'pull-in ended',
]);

it('disabling a user tells the page and closes the connection at once, and hands a failure to the queue', function (): void {
    createTenant();
    [$user] = connectedStaff();
    app(SessionRegistry::class)->register($user->tenantId(), $user->identifier(), 'fixture-live-session', CarbonImmutable::now());
    app(Illuminate\Contracts\Redis\Factory::class)->connection((string) config('session.connection'))
        ->setex(App\Support\Auth\Sessions\TenantPrefixedSessionHandler::keyFor($user->tenantId(), 'fixture-live-session'), 60, 'fixture');
    Event::fake([AccessChanged::class]);
    Queue::fake();
    Http::fake(['*' => Http::response('', 500)]);

    app(UserDisabler::class)->disable($user, CarbonImmutable::parse('2026-08-01T00:00:00Z'));

    Event::assertDispatched(AccessChanged::class);
    expect(peopleToClose())->toBe([$user->identifier()]);
});

it('signing out closes the live connection', function (): void {
    createTenant();
    [$user] = connectedStaff();
    Http::fake(['*' => Http::response('{}')]);
    Event::fake([AccessChanged::class]);

    test()->actingAs($user, 'staff')->withSession([])->postJson('https://localhost/logout')->assertOk();

    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), $user->identifier().'/terminate_connections'));
});

it('a session that ran out by itself is found by the sweep; somebody with a session is left alone', function (): void {
    createTenant();
    [$gone] = connectedStaff();
    [$here] = connectedStaff();
    $tenantId = $here->tenantId();
    app(SessionRegistry::class)->register($tenantId, $here->identifier(), 'fixture-open-session', CarbonImmutable::now());
    app(Illuminate\Contracts\Redis\Factory::class)->connection((string) config('session.connection'))
        ->setex(App\Support\Auth\Sessions\TenantPrefixedSessionHandler::keyFor($tenantId, 'fixture-open-session'), 60, 'fixture');
    Event::fake([AccessChanged::class]);
    Http::fake([
        '*/channels*' => Http::response(['channels' => [
            "private-tenant.{$tenantId}.user.{$gone->identifier()}" => (object) [],
            "private-tenant.{$tenantId}.user.{$here->identifier()}" => (object) [],
            "private-tenant.{$tenantId}.inbox" => (object) [],
        ]]),
        '*' => Http::response('{}'),
    ]);

    expect(Artisan::call('auth:close-ended-connections'))->toBe(0);

    Http::assertSent(fn (Request $r): bool => str_contains($r->url(), $gone->identifier().'/terminate_connections'));
    Http::assertNotSent(fn (Request $r): bool => str_contains($r->url(), $here->identifier().'/terminate_connections'));
});

it('FR-10: an ended session is announced as exactly that; a changed right is not — the page may keep listening only after the first', function (): void {
    createTenant();
    [$user] = connectedStaff();
    Http::fake(['*' => Http::response('{}')]);
    Event::fake([AccessChanged::class]);

    app(App\Support\Auth\Sessions\SessionRevoker::class)
        ->revoke($user->tenantId(), $user->identifier(), 'fixture-oldest-session', reason: 'concurrent_session_cap');
    runClose(new CloseLiveConnections([$user->identifier()]));

    expect(Event::dispatched(AccessChanged::class)->map(fn (array $call): array => $call[0]->broadcastWith())->all())
        ->toBe([['v' => 1, 'reason' => 'session_ended'], ['v' => 1]]);
});

it('SEC-01: a signal that the version before put in the queue still arrives after an update', function (): void {
    $class = AccessChanged::class;
    $queued = sprintf('O:%d:"%s":2:{s:8:"tenantId";s:1:"t";s:6:"userId";s:1:"u";}', strlen($class), $class);
    $event = unserialize($queued);

    expect($event)->toBeInstanceOf($class)
        ->and($event->broadcastWith())->toBe(['v' => 1]);
});

it('FR-10: when the close after an ended session fails, every new try says "a session ended" again, never "your rights changed"', function (): void {
    createTenant();
    [$user] = connectedStaff();
    Event::fake([AccessChanged::class]);
    Queue::fake();
    Http::fakeSequence()->push('', 500)->push('', 500)->push('', 500)->push('{}');

    app(App\Support\Auth\Sessions\SessionRevoker::class)
        ->revoke($user->tenantId(), $user->identifier(), 'fixture-oldest-session', reason: 'concurrent_session_cap');
    foreach ([2, 3, 4] as $attempt) {
        $job = Queue::pushed(CloseLiveConnections::class)->sole();
        expect($job->attempt)->toBe($attempt);
        Queue::fake();
        runClose(unserialize(serialize($job))); // as it comes out of the queue
    }

    Http::assertSentCount(4); // the closing itself was asked for each time, and the fourth worked
    Queue::assertNotPushed(CloseLiveConnections::class);
    expect(Event::dispatched(AccessChanged::class)->map(fn (array $call): array => $call[0]->broadcastWith())->all())
        ->toBe(array_fill(0, 4, ['v' => 1, 'reason' => 'session_ended']));
});

it('SEC-01: when the close after a change of rights fails, every new try forgets the cached rights and says "your rights changed"', function (): void {
    createTenant();
    [$user, $role] = connectedStaff();
    $maps = app(CapabilityMapProvider::class);
    Event::fake([AccessChanged::class]);
    Queue::fake();
    Http::fake(['*' => Http::response('', 500)]);

    app(LiveConnections::class)->rightsChanged([$user->identifier()]);
    foreach ([1, 2, 3] as $attempt) {
        $job = Queue::pushed(CloseLiveConnections::class)->sole();
        expect($job->attempt)->toBe($attempt);
        // A request that was still reading put the old rights into the cache once more.
        DB::table('roles')->where('id', $role->getKey())->update(['permissions' => json_encode(['tickets.view'])]);
        app(CapabilityCacheInvalidator::class)->clear($user->identifier());
        expect($maps->mapFor($user->fresh())->allows('tickets.view'))->toBeTrue();
        DB::table('roles')->where('id', $role->getKey())->update(['permissions' => json_encode(['conversations.view'])]);

        Queue::fake();
        runClose(unserialize(serialize($job)));
        expect($maps->mapFor($user->fresh())->allows('tickets.view'))->toBeFalse();
    }

    expect(Event::dispatched(AccessChanged::class)->map(fn (array $call): array => $call[0]->broadcastWith())->all())
        ->toBe(array_fill(0, 3, ['v' => 1]));
});

it('SEC-01: a close that the version before put in the queue still runs after an update, and says "your rights changed"', function (): void {
    createTenant();
    [$user] = connectedStaff();
    Event::fake([AccessChanged::class]);
    Http::fake(['*' => Http::response('{}')]);

    // As it was written before there was a reason: the field is not in it at all.
    $queued = preg_replace_callback('/^(O:\d+:"[^"]+":)(\d+)(:\{.*)s:6:"reason";N;(.*)$/s', static fn (array $m): string => $m[1].($m[2] - 1).$m[3].$m[4], serialize(new CloseLiveConnections([$user->identifier()], 2)));
    expect($queued)->not->toContain('"reason"');
    runClose(unserialize($queued));

    expect(Event::dispatched(AccessChanged::class)->map(fn (array $call): array => $call[0]->broadcastWith())->all())->toBe([['v' => 1]]);
});
