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
