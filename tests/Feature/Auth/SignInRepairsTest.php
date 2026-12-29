<?php

declare(strict_types=1);

use App\Models\User;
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
 * A remembered sign-in; returns the two durable cookies a browser would keep.
 *
 * @return array{0: string, 1: Cookie, 2: Cookie}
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

    signInRepairForget();

    return [$recallerName, $recaller, $hint];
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
    [$recallerName, $recaller, $hint] = signInRepairRemembered('forced-out@fixture.example');

    // POSITIVE CONTROL: before the forced sign-out the cookie DOES sign in.
    test()->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.random_int(2, 250)])
        ->withUnencryptedCookie($recallerName, (string) $recaller->getValue())
        ->withUnencryptedCookie(TenantHint::COOKIE, (string) $hint->getValue())
        ->get('https://localhost/security')
        ->assertOk();
    signInRepairForget();

    // An admin signs the person out everywhere.
    asTenant($user->tenantId(), fn (): array => app(SessionRevoker::class)->revokeAllFor($user->tenantId(), $user->identifier(), 'admin_forced'));
    signInRepairForget();

    $response = test()->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.random_int(2, 250)])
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
