<?php

declare(strict_types=1);

use App\Models\User;
use App\Support\Tenancy\RlsSession;
use App\Support\Tenancy\TenantContext;

/*
|--------------------------------------------------------------------------
| Doc 02 FR-08/BR-02 — the Staff screen offers clearing a colleague's two-step sign-in,
| to the people who may do it, for the people who have it on.
|--------------------------------------------------------------------------
*/

/** @param list<string> $permissions */
function clearTwoFactorScene(array $permissions): array
{
    $tenant = createTenant();
    [$actor, $with, $without] = asTenant($tenant, static fn (): array => [
        grantPermissions(User::factory()->create(['name' => 'Fixture Admin', 'two_factor_confirmed_at' => '2026-01-01T00:00:00Z']), $permissions, 'Fixture Clear Role'),
        User::factory()->create(['name' => 'Fixture With', 'two_factor_confirmed_at' => '2026-01-01T00:00:00Z']),
        User::factory()->create(['name' => 'Fixture Without']),
    ]);
    activateTenant($tenant);
    clearTwoFactorFresh();

    return [$tenant, $actor, $with, $without];
}

function clearTwoFactorFresh(): void
{
    app(TenantContext::class)->clear();
    app(RlsSession::class)->clear();
}

/** @return array<string, bool> person id → the button is offered */
function clearTwoFactorOffers(User $actor): array
{
    clearTwoFactorFresh();
    $people = test()->actingAs($actor, 'staff')->get('https://localhost/admin/staff')->assertOk()->viewData('page')['props']['people'];

    return collect($people)->pluck('can_clear_two_factor', 'id')->all();
}

it('offers it only for a colleague who has two-step sign-in on, never for oneself', function (): void {
    [, $actor, $with, $without] = clearTwoFactorScene(['admin.users.manage', 'admin.2fa.reset']);

    expect(clearTwoFactorOffers($actor))->toEqual([
        $actor->identifier() => false,
        $with->identifier() => true,
        $without->identifier() => false,
    ]);
});

it('offers nothing to a person without the key, and the door refuses them too', function (): void {
    [, $actor, $with] = clearTwoFactorScene(['admin.users.manage']);

    expect(array_filter(clearTwoFactorOffers($actor)))->toBe([]);
    test()->actingAs($actor, 'staff')
        ->deleteJson("https://localhost/api/staff/admin/users/{$with->identifier()}/two-factor", ['confirm_name' => 'Fixture With'])
        ->assertStatus(403);
});

it('clears it on the typed name, says so in the list, and answers a wrong name or a stranger in words', function (): void {
    [$tenant, $actor, $with] = clearTwoFactorScene(['admin.users.manage', 'admin.2fa.reset']);
    [, $foreigner] = clearTwoFactorScene([]);
    $clear = function (string $id, array $body) use ($actor) {
        clearTwoFactorFresh();

        return test()->actingAs($actor, 'staff')->deleteJson("https://localhost/api/staff/admin/users/{$id}/two-factor", $body);
    };

    $clear($with->identifier(), [])->assertStatus(422)->assertJsonPath('errors.confirm_name.0', __('auth.2fa.confirm_name_mismatch'));
    $clear($with->identifier(), ['confirm_name' => 'Fixture with'])->assertStatus(422);
    $clear($foreigner->identifier(), ['confirm_name' => 'Fixture Admin'])->assertStatus(404);
    $clear('not-a-uuid', ['confirm_name' => 'x'])->assertStatus(404);
    expect(clearTwoFactorOffers($actor)[$with->identifier()])->toBeTrue();

    $clear($with->identifier(), ['confirm_name' => 'Fixture With'])->assertOk();
    expect(clearTwoFactorOffers($actor)[$with->identifier()])->toBeFalse();
    $clear($with->identifier(), ['confirm_name' => 'Fixture With'])
        ->assertStatus(422)->assertJsonPath('detail', __('auth.2fa.not_enabled_for_user'));
});

it('sends a person who wants their own off to the Security page, where a code proves it is them', function (): void {
    [$tenant, $actor] = clearTwoFactorScene(['admin.users.manage', 'admin.2fa.reset']);

    test()->actingAs($actor, 'staff')
        ->deleteJson("https://localhost/api/staff/admin/users/{$actor->identifier()}/two-factor", ['confirm_name' => 'Fixture Admin'])
        ->assertStatus(422)->assertJsonPath('detail', __('auth.2fa.reset_own_on_security_page'));

    expect(asTenant($tenant, fn () => $actor->refresh()->hasTwoFactorEnabled()))->toBeTrue();
});
