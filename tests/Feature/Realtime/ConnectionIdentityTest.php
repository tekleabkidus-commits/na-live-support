<?php

declare(strict_types=1);

use App\Models\User;
use App\Support\Tenancy\RlsSession;
use App\Support\Tenancy\TenantContext;

/*
|--------------------------------------------------------------------------
| Doc 02 FR-12 / Doc 07 SEC-01 — a private channel is authorized WITH its owner's id
|--------------------------------------------------------------------------
|
| Reverb stops at the first connection that has no user id, so a nameless one keeps
| everybody's connection open. The id is signed: a page cannot change it.
*/

function signedFor(array $body, string $channel, string $socketId): bool
{
    $expected = hash_hmac('sha256', $socketId.':'.$channel.':'.$body['channel_data'], (string) config('reverb.apps.apps.0.secret'));

    return hash_equals(config('reverb.apps.apps.0.key').':'.$expected, $body['auth']);
}

beforeEach(fn () => config(['broadcasting.default' => 'reverb']));

it('names a member of staff on their private channels', function (): void {
    $tenant = createTenant();
    $user = grantPermissions(User::factory()->create(), ['tickets.view']);
    activateTenant($tenant);
    app(TenantContext::class)->clear();
    app(RlsSession::class)->clear();
    require base_path('routes/channels.php');
    $channel = "private-tenant.{$tenant->identifier()}.user.{$user->identifier()}";

    $body = test()->actingAs($user, 'staff')
        ->postJson('https://localhost/broadcasting/auth', ['channel_name' => $channel, 'socket_id' => '123.456'])
        ->assertOk()->json();

    expect(json_decode($body['channel_data'], true))->toBe(['user_id' => $user->identifier()])
        ->and(signedFor($body, $channel, '123.456'))->toBeTrue();
});

it('names a website visitor so that they can never be taken for staff', function (): void {
    [$tenant, , $key] = widgetFixture();
    $issued = widgetSession($key)->assertCreated();
    require base_path('routes/channels.php');
    $visitorId = (string) $issued->json('visitor_id');
    $channel = "private-tenant.{$tenant->identifier()}.visitor.{$visitorId}.thread";

    app(TenantContext::class)->clear();
    app(RlsSession::class)->clear();
    app('auth')->forgetGuards();
    $body = test()->withHeaders(['Origin' => WIDGET_ORIGIN, 'Authorization' => 'Bearer '.$key, 'X-Visitor-Token' => $issued->json('token')])
        ->withUnencryptedCookie('nlw_visitor', visitorCookieFrom($issued))->withCredentials()
        ->postJson('https://localhost/api/widget/v1/broadcasting/auth', ['channel_name' => $channel, 'socket_id' => '123.456'])
        ->assertOk()->json();

    expect(json_decode($body['channel_data'], true))->toBe(['user_id' => 'visitor:'.$visitorId])
        ->and(signedFor($body, $channel, '123.456'))->toBeTrue();
});
