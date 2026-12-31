<?php

declare(strict_types=1);

use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * Doc 16 scene helpers (the shape of SmsSupport): a running company, one person with exactly the
 * given rights, and the JSON client of `/admin/settings`. The company is bound again after each
 * request, because the request's own end takes it off.
 *
 * @param  list<string>  $permissions
 * @return array{0: Tenant, 1: User}
 */
function settingsScene(array $permissions = ['settings.view', 'settings.edit', 'features.toggle', 'languages.manage']): array
{
    $tenant = createTenant();
    activateTenant($tenant);
    bindTenant($tenant);
    $user = ticketActor($permissions, 'Fixture Settings Role');
    bindTenant($tenant);
    $GLOBALS['__settings_tenant'] = $tenant;

    return [$tenant, $user];
}

/** One more person of the same company, with their own role. @param list<string> $permissions */
function settingsPerson(array $permissions, string $role): User
{
    $user = ticketActor($permissions, $role);
    bindTenant($GLOBALS['__settings_tenant']);

    return $user;
}

/** @param array<string, mixed> $body */
function settingsApi(User $user, string $method, string $path, array $body = []): TestResponse
{
    $response = test()->actingAs($user, 'staff')->json($method, 'https://localhost/admin/settings'.$path, $body);
    bindTenant($GLOBALS['__settings_tenant']);

    return $response;
}

function settingsPage(User $user, string $path): TestResponse
{
    $response = test()->actingAs($user, 'staff')->get('https://localhost/admin/settings'.$path);
    bindTenant($GLOBALS['__settings_tenant']);

    return $response;
}

/** @return list<array<string, mixed>> what the audit log says under this key, oldest first */
function auditPayloads(string $action): array
{
    return DB::table('audit_log')->where('action_key', $action)->orderBy('id')->pluck('payload')
        ->map(static fn (string $p): array => json_decode($p, true))->all();
}

/** @return list<array<string, mixed>> the events of this name that wait to go out, oldest first */
function outboxPayloads(string $name): array
{
    return DB::table('outbox')->where('name', $name)->orderBy('id')->pluck('payload')
        ->map(static fn (string $p): array => json_decode($p, true))->all();
}
