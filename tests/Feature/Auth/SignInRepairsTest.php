<?php

declare(strict_types=1);

use App\Models\User;
use App\Support\Auth\Sessions\RememberLimit;
use App\Support\Auth\Sessions\SessionRevoker;
use App\Support\Auth\Sessions\TenantHint;
use App\Support\Tenancy\RlsSession;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\SessionGuard;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpFoundation\Cookie;

/*
|--------------------------------------------------------------------------
| Sign-in repairs (Doc 02 FR-10, FR-11, FR-12, FR-13).
|
|  4. the tenant-hint cookie was set only at sign-in, with a 120-minute life,
|     so a working agent's inbox died two hours after sign-in;
|  5. sign-out for a person who ticked "Remember me" (a reviewer expected an
|     error — tested here first);
|  6. a forced sign-out left the remember token unchanged, so the old cookie
|     signed the person in again.
|--------------------------------------------------------------------------
*/

/** @return array{0: App\Models\Tenant, 1: User} */
function signInRepairUser(string $email, array $attributes = []): array
{
    $tenant = createTenant();
    $user = asTenant($tenant, fn (): User => grantAllPermissions(User::factory()->create($attributes + [
        'email' => $email,
        'password' => Hash::make('the-correct-password'),
        'password_set_at' => now(),
    ])));
    activateTenant($tenant);
    app(TenantContext::class)->clear();
    app(RlsSession::class)->clear();

    return [$tenant, $user];
}

/** A fresh request has no tenant bound and no resolved user — like a new worker cycle. */
function signInRepairForget(): void
{
    app(TenantContext::class)->clear();
    app(RlsSession::class)->clear();
    test()->flushSession();
    // The guard itself is dropped, not only its user: a SessionGuard remembers
    // that it already tried the remember cookie once, and a second request in
    // the same process would then never try it again — a false "signed out".
    app('auth')->forgetGuards();
}

/** The stored remember token, read on the test's own connection under the user's tenant. */
function signInRepairToken(User $user): string
{
    signInRepairForget();
    /** @var string|null $token */
    $token = asTenant($user->tenantId(), fn (): mixed => Illuminate\Support\Facades\DB::table('users')->where('id', $user->identifier())->value('remember_token'));
    signInRepairForget();

    return (string) $token;
}

/**
 * A remembered sign-in; returns the durable cookies a browser would keep: the
 * remember cookie, the tenant hint, and the cookie that says when the full
 * sign-in happened (FR-13, RememberLimit).
 *
 * @return array{0: string, 1: Cookie, 2: Cookie, 3: string}
 */
function signInRepairRemembered(string $email): array
{
    $login = test()->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.random_int(2, 250)])
        ->post('https://localhost/login', ['email' => $email, 'password' => 'the-correct-password', 'remember' => true]);

    $guard = auth('staff');
    /** @var SessionGuard $guard */
    $recallerName = $guard->getRecallerName();
    $cookies = collect($login->baseResponse->headers->getCookies());
    /** @var Cookie|null $recaller */
    $recaller = $cookies->first(fn (Cookie $c): bool => $c->getName() === $recallerName);
    /** @var Cookie|null $hint */
    $hint = $cookies->first(fn (Cookie $c): bool => $c->getName() === TenantHint::COOKIE);
    expect($recaller)->not->toBeNull('a remembered sign-in issued no remember cookie')
        ->and($hint)->not->toBeNull('the sign-in answer carried no tenant-hint cookie');
    assert($recaller instanceof Cookie && $hint instanceof Cookie);
    /** @var Cookie|null $since */
    $since = $cookies->first(fn (Cookie $c): bool => $c->getName() === RememberLimit::COOKIE);

    signInRepairForget();

    return [$recallerName, $recaller, $hint, (string) $since?->getValue()];
}

function signInRepairHintCookie(Illuminate\Testing\TestResponse $response): ?Cookie
{
    /** @var Cookie|null $cookie */
    $cookie = collect($response->baseResponse->headers->getCookies())
        ->first(fn (Cookie $c): bool => $c->getName() === TenantHint::COOKIE);

    return $cookie;
}

// ── Item 4 ──────────────────────────────────────────────────────────────────

it('FR-10/FR-11: every signed-in answer RENEWS the tenant-hint cookie — same tenant, a fresh life of session.lifetime', function (): void {
    [$tenant, $user] = signInRepairUser('renew@fixture.example');
    $hint = app(TenantHint::class);

    // 100 minutes into the shift: 20 minutes before the sign-in cookie dies.
    CarbonImmutable::setTestNow($later = CarbonImmutable::now()->addMinutes(100));
    Illuminate\Support\Carbon::setTestNow($later);

    $response = test()
        ->actingAs($user, 'staff')
        ->withUnencryptedCookie(TenantHint::COOKIE, $hint->sign($tenant->id))
        ->getJson('https://localhost/api/staff/settings');
    $response->assertOk();

    $renewed = signInRepairHintCookie($response);
    expect($renewed)->not->toBeNull('a signed-in answer did not renew the tenant hint — the inbox dies 120 minutes after sign-in');
    assert($renewed instanceof Cookie);

    $lifetime = (int) config('session.lifetime');
    expect($hint->verify((string) $renewed->getValue()))->toBe($tenant->id)
        ->and($renewed->getExpiresTime())->toBe($later->addMinutes($lifetime)->getTimestamp())
        ->and($renewed->isHttpOnly())->toBeTrue()
        ->and($renewed->isSecure())->toBeTrue();
});

it('a guest answer and a refused answer carry NO tenant hint — only a signed-in answer renews it', function (): void {
    signInRepairUser('norenew@fixture.example');

    $guestPage = test()->get('https://localhost/login');
    $guestPage->assertOk();
    expect(signInRepairHintCookie($guestPage))->toBeNull('a guest was handed a tenant hint');

    $refused = test()->getJson('https://localhost/api/staff/settings');
    expect($refused->getStatusCode())->not->toBe(200)
        ->and(signInRepairHintCookie($refused))->toBeNull('a refused request was handed a tenant hint');
});

// ── Item 5 (the reviewer's worry, tested first) ─────────────────────────────

it('FR-13: sign-out works for a person who ticked "Remember me" — no error, and the old remember cookie is dead afterwards', function (): void {
    [, $user] = signInRepairUser('remembered-out@fixture.example');
    [$recallerName, $recaller, $hint] = signInRepairRemembered('remembered-out@fixture.example');

    $before = signInRepairToken($user);
    expect($before)->not->toBe('');

    $out = test()->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.random_int(2, 250)])
        ->actingAs($user, 'staff')
        ->withSession([])
        ->withUnencryptedCookie($recallerName, (string) $recaller->getValue())
        ->withUnencryptedCookie(TenantHint::COOKIE, (string) $hint->getValue())
        ->postJson('https://localhost/logout');

    expect($out->getStatusCode())->toBe(200, 'sign-out failed for a remembered user: '.($out->exception?->getMessage() ?? ''));
    $out->assertJsonPath('status', 'signed_out');

    expect(signInRepairToken($user))->not->toBe($before, 'sign-out left the remember token as it was');

    signInRepairForget();
    test()->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.random_int(2, 250)])
        ->withUnencryptedCookie($recallerName, (string) $recaller->getValue())
        ->withUnencryptedCookie(TenantHint::COOKIE, (string) $hint->getValue())
        ->get('https://localhost/security')
        ->assertRedirect('https://localhost/login');
});

// ── Item 6 ──────────────────────────────────────────────────────────────────

it('FR-12/FR-13: after a forced sign-out EVERYWHERE the old remember cookie signs nobody in', function (): void {
    [, $user] = signInRepairUser('forced-out@fixture.example');
    [$recallerName, $recaller, $hint, $since] = signInRepairRemembered('forced-out@fixture.example');

    // POSITIVE CONTROL: before the forced sign-out the cookie DOES sign in.
    test()->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.random_int(2, 250)])
        ->withUnencryptedCookie(RememberLimit::COOKIE, $since)
        ->withUnencryptedCookie($recallerName, (string) $recaller->getValue())
        ->withUnencryptedCookie(TenantHint::COOKIE, (string) $hint->getValue())
        ->get('https://localhost/security')
        ->assertOk();
    signInRepairForget();

    // An admin signs the person out everywhere.
    asTenant($user->tenantId(), fn (): array => app(SessionRevoker::class)->revokeAllFor($user->tenantId(), $user->identifier(), 'admin_forced'));
    signInRepairForget();

    $response = test()->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.random_int(2, 250)])
        ->withUnencryptedCookie(RememberLimit::COOKIE, $since)
        ->withUnencryptedCookie($recallerName, (string) $recaller->getValue())
        ->withUnencryptedCookie(TenantHint::COOKIE, (string) $hint->getValue())
        ->get('https://localhost/security');

    $response->assertRedirect('https://localhost/login');
    expect(auth('staff')->user())->toBeNull('the old remember cookie signed the person in again after a forced sign-out');
});

it('FR-12: signing ONE device out also ends "Remember me" — the remember cookie that device holds signs nobody in', function (): void {
    [, $user] = signInRepairUser('one-device@fixture.example');
    [$recallerName, $recaller, $hint] = signInRepairRemembered('one-device@fixture.example');

    // Another device of the same person is live; the person signs it out
    // through the REAL devices-screen door.
    $otherSession = 'other-device-session-id';
    $connection = config('session.connection');
    app(Illuminate\Contracts\Redis\Factory::class)->connection(is_string($connection) ? $connection : 'default')
        ->setex(App\Support\Auth\Sessions\TenantPrefixedSessionHandler::keyFor($user->tenantId(), $otherSession), 3600, 'planted-session');
    app(App\Support\Auth\Sessions\SessionRegistry::class)->register($user->tenantId(), $user->identifier(), $otherSession, CarbonImmutable::now());

    test()->actingAs($user, 'staff')
        ->withSession([])
        ->withUnencryptedCookie(TenantHint::COOKIE, (string) $hint->getValue())
        ->deleteJson('https://localhost/api/staff/security/sessions/'.hash('sha256', $otherSession))
        ->assertOk()->assertJsonPath('status', 'revoked');
    signInRepairForget();

    test()->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.random_int(2, 250)])
        ->withUnencryptedCookie($recallerName, (string) $recaller->getValue())
        ->withUnencryptedCookie(TenantHint::COOKIE, (string) $hint->getValue())
        ->get('https://localhost/security')
        ->assertRedirect('https://localhost/login');
});

it('NEGATIVE CONTROL: revoking sessions of a person with NO remember token does not invent one', function (): void {
    [, $user] = signInRepairUser('never-remembered@fixture.example', ['remember_token' => null]);
    expect(signInRepairToken($user))->toBe('');

    asTenant($user->tenantId(), fn (): array => app(SessionRevoker::class)->revokeAllFor($user->tenantId(), $user->identifier(), 'admin_forced'));

    expect(signInRepairToken($user))->toBe('');
});

it('item 5/7: every staff page carries the account words in the person\'s language; a visitor gets none', function (): void {
    foreach (['en', 'am'] as $locale) {
        [$tenant, $user] = signInRepairUser("words-{$locale}@fixture.example", ['locale' => $locale]);

        foreach (['first', 'second'] as $request) {
            // What Octane itself does before each request it serves.
            (new Laravel\Octane\Listeners\PrepareInertiaForNextOperation)->handle((object) ['sandbox' => app()]);
            $props = test()->actingAs($user, 'staff')->get('https://localhost/security')->assertOk()->viewData('page')['props'];

            expect($props['account_nav'] ?? null)->toBe([
                'security_href' => '/security',
                'sign_in_href' => '/login',
                'label' => trans('auth.account.label', [], $locale),
                'security' => trans('auth.account.security', [], $locale),
                'sign_out' => trans('auth.account.sign_out', [], $locale),
                'sign_out_failed' => trans('auth.account.sign_out_failed', [], $locale),
                'unsent_warning' => trans('auth.account.unsent_warning', [], $locale),
                'stay_signed_in' => trans('auth.account.stay_signed_in', [], $locale),
                'sign_out_anyway' => trans('auth.account.sign_out_anyway', [], $locale),
                'signed_out' => trans('auth.account.signed_out', [], $locale),
                'sign_in_again' => trans('auth.account.sign_in_again', [], $locale),
                'signed_out_hint' => trans('auth.account.signed_out_hint', [], $locale),
            ], "the {$request} {$locale} request");
        }
        signInRepairForget();
    }

    expect(trans('auth.account.signed_out', [], 'en').' '.trans('auth.account.sign_in_again', [], 'en'))
        ->toBe('You are signed out. Sign in again.')
        ->and(trans('auth.account.sign_out', [], 'am'))->not->toBe(trans('auth.account.sign_out', [], 'en'));

    $visitor = test()->get('https://localhost/login')->assertOk()->viewData('page')['props'];
    expect($visitor['account_nav'] ?? null)->toBeNull();
});

// ── Review of 2026-12-29 ────────────────────────────────────────────────────
// FR-11/FR-13: "Remember me" extends only the cookie lifetime, to the ABSOLUTE
// limit. The absolute limit counts from the full sign-in (password, and 2FA
// where owed) and "Remember me" never starts it again.

/**
 * One request of a browser that keeps its cookies. The jar never drops a
 * cookie because time passed — the server must not rely on the client's
 * honesty about expiry — only when the server itself clears it.
 *
 * @param  array<string, string>  $jar
 */
function signInRepairVisit(array &$jar, string $method = 'GET', string $uri = '/security', bool $json = false): Illuminate\Testing\TestResponse
{
    signInRepairForget();
    $browser = test()->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.random_int(2, 250)])->withUnencryptedCookies($jar);
    $response = match (true) {
        $json => $browser->getJson('https://localhost'.$uri),
        $method === 'POST' => $browser->post('https://localhost'.$uri),
        default => $browser->get('https://localhost'.$uri),
    };

    foreach ($response->baseResponse->headers->getCookies() as $cookie) {
        $expires = $cookie->getExpiresTime();
        if ($expires !== 0 && $expires < CarbonImmutable::now()->getTimestamp()) {
            unset($jar[$cookie->getName()]);

            continue;
        }
        $jar[$cookie->getName()] = (string) $cookie->getValue();
    }

    return $response;
}

function signInRepairClock(CarbonImmutable $now): void
{
    CarbonImmutable::setTestNow($now);
    Illuminate\Support\Carbon::setTestNow($now);
}

/**
 * A remembered sign-in at $at; returns the browser's cookie jar.
 *
 * @return array<string, string>
 */
function signInRepairRememberedJar(string $email, CarbonImmutable $at): array
{
    // The REAL session store (the suite's default keeps no session between
    // requests): the browser's session is carried from request to request.
    config(['session.driver' => 'tenant-redis']);
    app('session')->forgetDrivers();
    signInRepairClock($at);
    signInRepairForget();
    $login = test()->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.random_int(2, 250)])
        ->post('https://localhost/login', ['email' => $email, 'password' => 'the-correct-password', 'remember' => true]);

    $jar = [];
    foreach ($login->baseResponse->headers->getCookies() as $cookie) {
        $jar[$cookie->getName()] = (string) $cookie->getValue();
    }
    $guard = auth('staff');
    assert($guard instanceof SessionGuard);
    expect($jar)->toHaveKey($guard->getRecallerName());

    return $jar;
}

afterEach(function (): void {
    CarbonImmutable::setTestNow();
    Illuminate\Support\Carbon::setTestNow();
});

it('FR-13: the remember cookie lives to the ABSOLUTE limit (auth.session.absolute_hours) — not longer', function (): void {
    signInRepairUser('remember-life@fixture.example');
    signInRepairClock($start = CarbonImmutable::parse('2026-12-29T08:00:00Z'));
    signInRepairForget();

    $login = test()->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.random_int(2, 250)])
        ->post('https://localhost/login', ['email' => 'remember-life@fixture.example', 'password' => 'the-correct-password', 'remember' => true]);

    $guard = auth('staff');
    assert($guard instanceof SessionGuard);
    /** @var Cookie|null $recaller */
    $recaller = collect($login->baseResponse->headers->getCookies())->first(fn (Cookie $c): bool => $c->getName() === $guard->getRecallerName());
    assert($recaller instanceof Cookie);

    $hours = app(App\Support\Auth\Sessions\SessionLifetimePolicy::class)->absoluteHours();
    expect($hours)->toBe(72)
        ->and($recaller->getExpiresTime())->toBe($start->addHours($hours)->getTimestamp());
});

it('FR-11/FR-13: signed in with "Remember me" and active every hour — refused after the absolute limit, and the remember cookie does not sign in again', function (): void {
    signInRepairUser('remember-72@fixture.example');
    $start = CarbonImmutable::parse('2026-12-29T08:00:00Z');
    $jar = signInRepairRememberedJar('remember-72@fixture.example', $start);

    for ($hour = 1; $hour <= 71; $hour++) {
        signInRepairClock($start->addHours($hour));
        expect(signInRepairVisit($jar)->getStatusCode())->toBe(200, "a working person was refused at hour {$hour}");
    }

    // The absolute limit: the session ends…
    signInRepairClock($start->addHours(72)->addMinute());
    signInRepairVisit($jar)->assertRedirect('https://localhost/login');

    // …and the remember cookie the browser still holds starts no new one.
    signInRepairVisit($jar)->assertRedirect('https://localhost/login');
    expect(auth('staff')->user())->toBeNull('"Remember me" started a new session after the absolute limit');
});

it('FR-13: "Remember me" brings a person back after a lost session (positive control) — and that session still ends at the absolute limit of the FULL sign-in', function (): void {
    signInRepairUser('remember-back@fixture.example');
    $start = CarbonImmutable::parse('2026-12-29T08:00:00Z');
    $jar = signInRepairRememberedJar('remember-back@fixture.example', $start);

    // Hour 10: the session is gone (idle); the remember cookie signs in again.
    unset($jar[(string) config('session.cookie')]);
    signInRepairClock($start->addHours(10));
    signInRepairVisit($jar)->assertOk();

    for ($hour = 11; $hour <= 71; $hour++) {
        signInRepairClock($start->addHours($hour));
        expect(signInRepairVisit($jar)->getStatusCode())->toBe(200, "refused at hour {$hour}");
    }

    // 72 hours after the password was typed — not 72 hours after hour 10.
    signInRepairClock($start->addHours(72)->addMinute());
    signInRepairVisit($jar)->assertRedirect('https://localhost/login');
    signInRepairVisit($jar)->assertRedirect('https://localhost/login');
    expect(auth('staff')->user())->toBeNull();
});

it('FR-13: a session that ends IDLE and comes back by "Remember me" — on a page request or a data request — still ends at the absolute limit of the full sign-in', function (bool $json): void {
    signInRepairUser('remember-idle@fixture.example');
    $start = CarbonImmutable::parse('2026-12-29T08:00:00Z');
    $jar = signInRepairRememberedJar('remember-idle@fixture.example', $start);

    // Hour 9: idle for longer than the idle limit. The session ends on this request…
    signInRepairClock($start->addHours(9));
    signInRepairVisit($jar, 'GET', $json ? '/api/staff/settings' : '/security', $json);
    // …and "Remember me" brings the person back.
    signInRepairVisit($jar)->assertOk();

    // The person works on, never idle for 8 hours.
    foreach (range(15, 71, 7) as $hour) {
        signInRepairClock($start->addHours($hour));
        expect(signInRepairVisit($jar)->getStatusCode())->toBe(200, "refused at hour {$hour}");
    }

    signInRepairClock($start->addHours(72)->addMinute());
    signInRepairVisit($jar)->assertRedirect('https://localhost/login');
    signInRepairVisit($jar)->assertRedirect('https://localhost/login');
    expect(auth('staff')->user())->toBeNull();
})->with(['a page request' => [false], 'a data request' => [true]]);

it('FR-13: a remember cookie that cannot show WHEN the full sign-in happened signs nobody in', function (): void {
    signInRepairUser('remember-bare@fixture.example');
    [$recallerName, $recaller, $hint] = signInRepairRemembered('remember-bare@fixture.example');

    $bare = [$recallerName => (string) $recaller->getValue(), TenantHint::COOKIE => (string) $hint->getValue()];
    signInRepairVisit($bare)->assertRedirect('https://localhost/login');
    expect(auth('staff')->user())->toBeNull();
});

// FR-12/FR-13: "Remember me" ends BEFORE any page is told the session ended.

it('FR-12/FR-13: on sign-out, "Remember me" has ended before any page is told that the session ended', function (): void {
    [, $user] = signInRepairUser('order-out@fixture.example');
    $jar = signInRepairRememberedJar('order-out@fixture.example', CarbonImmutable::now());
    $before = signInRepairToken($user);

    $atSignal = null;
    Illuminate\Support\Facades\Event::listen(App\Events\Realtime\AccessChanged::class, function () use (&$atSignal, $user): void {
        $atSignal ??= Illuminate\Support\Facades\DB::table('users')->where('id', $user->identifier())->value('remember_token');
    });

    signInRepairVisit($jar, 'POST', '/logout');

    expect($atSignal)->not->toBeNull('no page was told that the session ended')
        ->and($atSignal)->not->toBe($before, 'pages were told before "Remember me" had ended');
});

it('FR-12/FR-13: on signing ONE device out, "Remember me" has ended before any page is told', function (): void {
    [, $user] = signInRepairUser('order-device@fixture.example');
    [, , $hint] = signInRepairRemembered('order-device@fixture.example');
    $before = signInRepairToken($user);

    $otherSession = 'order-device-session-id';
    $connection = config('session.connection');
    app(Illuminate\Contracts\Redis\Factory::class)->connection(is_string($connection) ? $connection : 'default')
        ->setex(App\Support\Auth\Sessions\TenantPrefixedSessionHandler::keyFor($user->tenantId(), $otherSession), 3600, 'planted-session');
    app(App\Support\Auth\Sessions\SessionRegistry::class)->register($user->tenantId(), $user->identifier(), $otherSession, CarbonImmutable::now());

    $atSignal = null;
    Illuminate\Support\Facades\Event::listen(App\Events\Realtime\AccessChanged::class, function () use (&$atSignal, $user): void {
        $atSignal ??= Illuminate\Support\Facades\DB::table('users')->where('id', $user->identifier())->value('remember_token');
    });

    test()->actingAs($user, 'staff')
        ->withSession([])
        ->withUnencryptedCookie(TenantHint::COOKIE, (string) $hint->getValue())
        ->deleteJson('https://localhost/api/staff/security/sessions/'.hash('sha256', $otherSession))
        ->assertOk();

    expect($atSignal)->not->toBeNull()->and($atSignal)->not->toBe($before, 'pages were told before "Remember me" had ended');
});

it('CONTROL: on a forced sign-out everywhere, "Remember me" has ended before any page is told', function (): void {
    [, $user] = signInRepairUser('order-forced@fixture.example');
    signInRepairRemembered('order-forced@fixture.example');
    $before = signInRepairToken($user);

    $otherSession = 'order-forced-session-id';
    $connection = config('session.connection');
    app(Illuminate\Contracts\Redis\Factory::class)->connection(is_string($connection) ? $connection : 'default')
        ->setex(App\Support\Auth\Sessions\TenantPrefixedSessionHandler::keyFor($user->tenantId(), $otherSession), 3600, 'planted-session');
    app(App\Support\Auth\Sessions\SessionRegistry::class)->register($user->tenantId(), $user->identifier(), $otherSession, CarbonImmutable::now());

    $atSignal = null;
    Illuminate\Support\Facades\Event::listen(App\Events\Realtime\AccessChanged::class, function () use (&$atSignal, $user): void {
        $atSignal ??= Illuminate\Support\Facades\DB::table('users')->where('id', $user->identifier())->value('remember_token');
    });

    asTenant($user->tenantId(), fn (): array => app(SessionRevoker::class)->revokeAllFor($user->tenantId(), $user->identifier(), 'admin_forced'));

    expect($atSignal)->not->toBeNull()->and($atSignal)->not->toBe($before);
});

it('FR-11: "Sign out" on a session that has already ended answers a normal success', function (): void {
    [, $user] = signInRepairUser('late-out@fixture.example');
    signInRepairClock($now = CarbonImmutable::parse('2026-12-29T08:00:00Z'));
    signInRepairForget();

    $long = $now->subHours(9)->toIso8601String();
    $out = test()->actingAs($user, 'staff')->withSession([
        App\Support\Auth\Sessions\SessionLifetimePolicy::ESTABLISHED_AT => $long,
        App\Support\Auth\Sessions\SessionLifetimePolicy::LAST_ACTIVITY_AT => $long,
    ])->postJson('https://localhost/logout');

    expect($out->getStatusCode())->toBe(200, 'sign-out on an ended session did not answer a success: '.($out->exception?->getMessage() ?? ''));
    $out->assertJsonPath('status', 'signed_out');
    expect(auth('staff')->check())->toBeFalse();
});
