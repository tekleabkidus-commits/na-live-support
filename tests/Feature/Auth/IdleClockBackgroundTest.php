<?php

declare(strict_types=1);

use App\Models\User;
use App\Support\Auth\Sessions\SessionLifetimePolicy;
use App\Support\Auth\Sessions\TenantHint;
use App\Support\Tenancy\RlsSession;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;

/*
|--------------------------------------------------------------------------
| Doc 02 FR-11, ruling of 2026-12-29 (docs/ANSWERS-FROM-DOC-AUTHOR.md):
| ONLY A PERSON'S ACTION IS ACTIVITY.
|
| The inbox asks the server by itself all day — the 30-second heartbeat, the
| status read, the sync poll, the socket authorisation, and the list/thread
| refreshes a live event or a timer causes. If those moved the idle clock, an
| open and forgotten inbox would never become idle; only the 72-hour limit
| would end it. They do not move it. The expiry CHECK still runs on them, so
| the idle session is ended by the very request that finds it.
|--------------------------------------------------------------------------
*/

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

/** @return array{0: App\Models\Tenant, 1: User} a person who may use the inbox */
function idleClockUser(string $email): array
{
    $tenant = createTenant();
    $user = asTenant($tenant, fn (): User => grantAllPermissions(User::factory()->create([
        'email' => $email, 'password_set_at' => now(),
    ])));
    activateTenant($tenant);
    idleClockForget();

    return [$tenant, $user];
}

/** A fresh request: no tenant bound, no resolved user, no carried session. */
function idleClockForget(): void
{
    app(TenantContext::class)->clear();
    app(RlsSession::class)->clear();
    test()->flushSession();
    app('auth')->forgetGuards();
}

/** One request of a session whose clocks stand where the test says. */
function idleClockRequest(User $user, CarbonImmutable $lastActivity, string $method, string $uri, array $headers = []): TestResponse
{
    idleClockForget();

    return test()->actingAs($user, 'staff')->withSession([
        SessionLifetimePolicy::ESTABLISHED_AT => $lastActivity->toIso8601String(),
        SessionLifetimePolicy::LAST_ACTIVITY_AT => $lastActivity->toIso8601String(),
    ])->json($method, 'https://localhost'.$uri, [], $headers);
}

dataset('requests the page makes by itself', [
    'the heartbeat' => ['POST', '/inbox/status/heartbeat', []],
    'the status read' => ['GET', '/inbox/status', []],
    'the sync poll' => ['GET', '/inbox/sync', []],
    'a list refresh caused by a live event' => ['GET', '/inbox/list?view=unassigned', ['X-Background-Request' => '1']],
]);

it('does NOT move the idle clock for a request the page makes by itself', function (string $method, string $uri, array $headers): void {
    [, $user] = idleClockUser('idle-bg@fixture.example');
    $start = CarbonImmutable::parse('2026-12-29T08:00:00Z');

    CarbonImmutable::setTestNow($start->addMinutes(100));
    idleClockRequest($user, $start, $method, $uri, $headers)->assertOk();

    expect(session()->get(SessionLifetimePolicy::LAST_ACTIVITY_AT))
        ->toBe($start->toIso8601String(), 'a background request moved the idle clock');
})->with('requests the page makes by itself');

it('SIGNS OUT an inbox that was open longer than the idle limit with only its own requests — Online, heartbeat only, 8 hours', function (string $method, string $uri, array $headers): void {
    [, $user] = idleClockUser('idle-out@fixture.example');
    $start = CarbonImmutable::parse('2026-12-29T08:00:00Z');

    // The page asks by itself every few minutes for 8 hours. Each request
    // carries the session the one before left behind — as a real browser does.
    $carried = $start;
    foreach ([120, 240, 360, 479] as $minute) {
        CarbonImmutable::setTestNow($start->addMinutes($minute));
        idleClockRequest($user, $carried, $method, $uri, $headers)->assertOk();
        $carried = CarbonImmutable::parse((string) session()->get(SessionLifetimePolicy::LAST_ACTIVITY_AT));
    }

    // At the limit the same request finds the session idle and ends it.
    CarbonImmutable::setTestNow($start->addMinutes(480));
    $response = idleClockRequest($user, $carried, $method, $uri, $headers);

    expect($response->isOk())->toBeFalse('an inbox with only its own requests was still signed in after the idle limit')
        ->and(auth('staff')->check())->toBeFalse()
        ->and(session()->get('auth.session_expired'))->toBeTrue();
    // The refused answer renews nothing.
    expect(collect($response->headers->getCookies())->first(fn ($c) => $c->getName() === TenantHint::COOKIE))->toBeNull();
})->with('requests the page makes by itself');

it('a real action in between keeps the person signed in: it moves the idle clock, and the hint cookie is renewed', function (): void {
    [, $user] = idleClockUser('idle-works@fixture.example');
    $start = CarbonImmutable::parse('2026-12-29T08:00:00Z');

    // The person opens another view after 5 hours: a real action.
    CarbonImmutable::setTestNow($action = $start->addMinutes(300));
    $response = idleClockRequest($user, $start, 'GET', '/inbox/list?view=unassigned');
    $response->assertOk();
    expect(session()->get(SessionLifetimePolicy::LAST_ACTIVITY_AT))->toBe($action->toIso8601String());
    expect(collect($response->headers->getCookies())->first(fn ($c) => $c->getName() === TenantHint::COOKIE))->not->toBeNull('the hint cookie was not renewed for a person who works');

    // 8 hours after sign-in, 3 hours after the action: the heartbeat still passes…
    CarbonImmutable::setTestNow($start->addMinutes(481));
    idleClockRequest($user, $action, 'POST', '/inbox/status/heartbeat')->assertOk();

    // …and 8 hours after the ACTION it does not.
    CarbonImmutable::setTestNow($action->addMinutes(480));
    expect(idleClockRequest($user, $action, 'POST', '/inbox/status/heartbeat')->isOk())->toBeFalse();
});

it('the socket authorisation is a background request too', function (): void {
    [, $user] = idleClockUser('idle-socket@fixture.example');
    $start = CarbonImmutable::parse('2026-12-29T08:00:00Z');

    CarbonImmutable::setTestNow($start->addMinutes(100));
    idleClockRequest($user, $start, 'POST', '/broadcasting/auth');

    expect(session()->get(SessionLifetimePolicy::LAST_ACTIVITY_AT))->toBe($start->toIso8601String());
});

it('a session with NO activity mark gets one even from a background request — the idle clock must start somewhere', function (): void {
    [, $user] = idleClockUser('idle-first@fixture.example');
    CarbonImmutable::setTestNow($now = CarbonImmutable::parse('2026-12-29T08:00:00Z'));
    idleClockForget();

    test()->actingAs($user, 'staff')->postJson('https://localhost/inbox/status/heartbeat')->assertOk();

    expect(session()->get(SessionLifetimePolicy::LAST_ACTIVITY_AT))->toBe($now->toIso8601String());
});

it('CONTROL: setting the status by hand IS a person\'s action — it moves the idle clock', function (): void {
    [, $user] = idleClockUser('idle-sets@fixture.example');
    $start = CarbonImmutable::parse('2026-12-29T08:00:00Z');

    CarbonImmutable::setTestNow($action = $start->addMinutes(100));
    idleClockForget();
    test()->actingAs($user, 'staff')->withSession([
        SessionLifetimePolicy::ESTABLISHED_AT => $start->toIso8601String(),
        SessionLifetimePolicy::LAST_ACTIVITY_AT => $start->toIso8601String(),
    ])->postJson('https://localhost/inbox/status', ['status' => 'away'])->assertSuccessful();

    expect(session()->get(SessionLifetimePolicy::LAST_ACTIVITY_AT))->toBe($action->toIso8601String());
});
