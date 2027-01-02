<?php

declare(strict_types=1);

use App\Models\User;
use App\Support\Settings\SettingsRepository;
use App\Support\Tenancy\RlsSession;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/*
|--------------------------------------------------------------------------
| Doc 02 FR-14/FR-15 — the change-password card, and the way back from an expired password.
|--------------------------------------------------------------------------
*/

/** @param array<string, mixed> $settings @param array<string, mixed> $person */
function passwordCardPerson(array $settings = [], array $person = []): array
{
    Http::fake(['*' => Http::response('', 200)]);
    $tenant = createTenant();
    $user = asTenant($tenant, function () use ($settings, $person): User {
        $user = grantPermissions(User::factory()->create(), ['settings.view'], 'Fixture Card Role');
        $user->forceFill(['password' => 'Current-Password-01', 'password_set_at' => '2026-01-01T00:00:00Z', ...$person])->save();
        foreach ($settings as $key => $value) {
            app(SettingsRepository::class)->set($key, $value);
        }

        return $user;
    });
    activateTenant($tenant);
    passwordCardFreshRequest();

    return [$tenant, $user];
}

function passwordCardFreshRequest(): void
{
    app(TenantContext::class)->clear();
    app(RlsSession::class)->clear();
}

/** @return array<string, mixed> the card's props as the page receives them */
function passwordCardProps(User $user): array
{
    passwordCardFreshRequest();

    return test()->actingAs($user, 'staff')->get('https://localhost/security')->assertOk()->viewData('page')['props']['password'];
}

it('shows the company\'s own password rules in words, in the reader\'s language', function (): void {
    [, $user] = passwordCardPerson([
        'auth.password.min_length' => 14,
        'auth.password.require_classes' => true,
        'auth.password.history' => 3,
        'auth.password.breach_check' => false,
    ], ['locale' => 'am']);

    $card = passwordCardProps($user);

    expect($card['expired'])->toBeFalse()
        ->and($card['minLength'])->toBe(14)
        ->and($card['rules'])->toBe([
            __('auth.password.rule_length', ['min' => 14], 'am'),
            __('auth.password.rule_classes', [], 'am'),
            __('auth.password.need_history', ['count' => 3], 'am'),
        ])
        ->and($card['copy']['title'])->toBe(__('auth.password.change_title', [], 'am'));
});

it('leads a person with an expired password to the card, and out again once it is changed', function (): void {
    [, $user] = passwordCardPerson(
        ['auth.password.max_age_days' => 30],
        ['password_changed_at' => '2026-01-01T00:00:00Z'],
    );
    $as = fn () => test()->actingAs($user, 'staff');

    $as()->get('https://localhost/')->assertRedirect('https://localhost/security');
    expect(passwordCardProps($user)['expired'])->toBeTrue();

    $change = ['current_password' => 'Current-Password-01', 'password' => 'A-Fresh-Replacement-01', 'password_confirmation' => 'A-Fresh-Replacement-01'];
    $as()->putJson('https://localhost/api/staff/security/password', ['current_password' => 'wrong'] + $change)
        ->assertStatus(422)->assertJsonPath('errors.current_password.0', __('auth.password.current_password_wrong'));
    $as()->putJson('https://localhost/api/staff/security/password', $change)->assertOk();

    expect(passwordCardProps($user)['expired'])->toBeFalse();
    $as()->getJson('https://localhost/api/staff/security/sessions')->assertOk();
});

it('lets somebody who owes two-step sign-in change an expired password first, because the expiry closes the enrolment doors', function (): void {
    [$tenant, $user] = passwordCardPerson(
        ['auth.password.max_age_days' => 30, 'auth.2fa.required_roles' => ['Fixture Card Role']],
        ['password_changed_at' => '2026-01-01T00:00:00Z'],
    );
    asTenant($tenant, fn () => DB::table('users')->where('id', $user->identifier())
        ->update(['two_factor_required_since' => DB::raw("now() - interval '10 days'")]));
    $as = fn () => test()->actingAs($user, 'staff');
    passwordCardFreshRequest();

    $as()->postJson('https://localhost/api/staff/security/2fa')->assertStatus(403)->assertJsonPath('code', 'password_expired');
    $as()->putJson('https://localhost/api/staff/security/password', [
        'current_password' => 'Current-Password-01', 'password' => 'A-Fresh-Replacement-01', 'password_confirmation' => 'A-Fresh-Replacement-01',
    ])->assertOk();
    $as()->postJson('https://localhost/api/staff/security/2fa')->assertOk();
});

/** @return Closure(string): Illuminate\Testing\TestResponse the change door, from an address of its own */
function passwordCardTry(User $user): Closure
{
    $ip = isolatedAuthIp();

    return function (string $current) use ($user, $ip): Illuminate\Testing\TestResponse {
        passwordCardFreshRequest();

        return test()->withServerVariables(['REMOTE_ADDR' => $ip])->actingAs($user, 'staff')->putJson('https://localhost/api/staff/security/password', [
            'current_password' => $current, 'password' => 'A-Fresh-Replacement-01', 'password_confirmation' => 'A-Fresh-Replacement-01',
        ]);
    };
}

it('FR-03, FR-04: a wrong current password counts as a wrong one at the sign-in, locks the account, and leaves the same record', function (): void {
    [$tenant, $user] = passwordCardPerson();
    $try = passwordCardTry($user);
    $row = fn (): object => asTenant($tenant, fn (): object => DB::table('users')->where('id', $user->identifier())->first(['failed_login_attempts', 'locked_until', 'password']));
    $before = $row()->password;

    foreach (range(1, 5) as $n) {
        $try('wrong-'.$n)->assertStatus(422)->assertJsonPath('errors.current_password.0', __('auth.password.current_password_wrong'));
    }
    expect((int) $row()->failed_login_attempts)->toBe(5)->and($row()->locked_until)->not->toBeNull();

    // Locked: the right password is refused too, here and at the sign-in, and nothing changed.
    $try('Current-Password-01')->assertStatus(422)->assertJsonPath('errors.current_password.0', __('auth.failed.locked'));
    expect($row()->password)->toBe($before);
    auth('staff')->forgetUser();
    test()->flushSession();
    passwordCardFreshRequest();
    test()->withServerVariables(['REMOTE_ADDR' => isolatedAuthIp()])
        ->postJson('https://localhost/login', ['email' => $user->getAttribute('email'), 'password' => 'Current-Password-01'])->assertStatus(422);

    $audit = fn (string $action): array => asTenant($tenant, fn (): array => DB::table('audit_log')->where('action_key', $action)->orderBy('created_at')->orderBy('id')->pluck('payload')->map(fn (string $json): array => json_decode($json, true))->all());
    expect(array_column($audit('auth.login.failed'), 'reason'))->toBe([...array_fill(0, 5, 'bad_credentials'), 'locked', 'locked'])
        ->and($audit('auth.lockout.locked'))->toHaveCount(1)
        ->and(json_encode($audit('auth.login.failed')))->not->toContain('wrong-1');
});

it('FR-03: the right password changes it and ends the window of wrong ones', function (): void {
    [$tenant, $user] = passwordCardPerson();
    $try = passwordCardTry($user);

    $counted = fn (): mixed => asTenant($tenant, fn (): mixed => DB::table('users')->where('id', $user->identifier())->value('failed_login_attempts'));

    $try('wrong')->assertStatus(422);
    $try('wrong')->assertStatus(422);
    expect($counted())->toBe(2);
    $try('Current-Password-01')->assertOk();
    expect($counted())->toBe(0);
});

it('SEC-05: the change door has the limit of the other doors that take a password', function (): void {
    [, $user] = passwordCardPerson();
    $try = passwordCardTry($user);

    $codes = array_map(fn (int $n): int => $try('wrong')->status(), range(1, 21));
    expect(array_slice($codes, 0, 20))->toBe(array_fill(0, 20, 422))->and($codes[20])->toBe(429);
});
