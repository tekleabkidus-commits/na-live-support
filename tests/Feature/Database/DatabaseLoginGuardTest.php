<?php

declare(strict_types=1);

use App\Support\Database\GuardedPostgresConnector;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/*
| ADR 0027 — what a managed host makes easy to get wrong: the owner login and the pooler.
| Connections are built directly through the connector, so the suite's own
| transaction on `pgsql` is never disturbed.
*/

/** @param  array<string, mixed>  $overrides */
function guardedConnect(string $name, array $overrides): PDO
{
    return (new GuardedPostgresConnector)->connect(array_merge(config()->array('database.connections.pgsql'), ['name' => $name], $overrides));
}

it('is the connector every Postgres connection uses', function (): void {
    expect(app('db.connector.pgsql'))->toBeInstanceOf(GuardedPostgresConnector::class);
});

it('refuses to serve tenants with a login that bypasses isolation', function (string $user, string $password): void {
    expect(fn () => guardedConnect('pgsql', ['username' => $user, 'password' => $password]))
        ->toThrow(RuntimeException::class, 'can bypass tenant isolation');
})->with([
    'the RLS-bypassing role' => ['platform_admin', 'platform_admin_local_password'],
    'a superuser' => ['postgres', 'postgres_local_password'],
]);

it('lets the app login serve, and the platform login keep its own connection', function (): void {
    expect(guardedConnect('pgsql', []))->toBeInstanceOf(PDO::class)
        ->and(guardedConnect('pgsql_platform', ['username' => 'platform_admin', 'password' => 'platform_admin_local_password']))->toBeInstanceOf(PDO::class);
});

it('refuses the connection pooler for every login, before it dials', function (string $name): void {
    expect(fn () => guardedConnect($name, ['host' => 'ep-fixture-123-pooler.eu-central-1.aws.neon.tech']))
        ->toThrow(RuntimeException::class, 'connection pooler');
})->with(['pgsql', 'pgsql_migrator', 'pgsql_platform', 'pgsql_owner']);

it('does not mistake an ordinary host for a pooler', function (string $host, bool $pooler): void {
    expect(GuardedPostgresConnector::isPooler($host))->toBe($pooler);
})->with([
    ['ep-fixture-123.eu-central-1.aws.neon.tech', false],
    ['postgres', false],
    ['ep-fixture-123-POOLER.example', true],
    ['ep-fixture-pooler', true],
]);

it('stops with plain words and changes nothing when the settings are wrong', function (): void {
    config([
        'database.connections.pgsql.host' => 'ep-fixture-1-pooler.example',
        'database.connections.pgsql.password' => 'short',
        'database.connections.pgsql_migrator.password' => str_repeat('Ab1', 12),
        'database.connections.pgsql_platform.password' => str_repeat('Ab1', 12),
        'database.connections.pgsql_platform.username' => 'someone',
    ]);

    expect(Artisan::call('db:provision-roles'))->toBe(1);
    $output = Artisan::output();

    expect($output)->toContain('DB_HOST is a connection pooler address')
        ->toContain('DB_APP_PASSWORD must be at least 32 characters')
        ->toContain('DB_PLATFORM_PASSWORD is the same as another one')
        ->toContain('DB_PLATFORM_USERNAME must be exactly "platform_admin"')
        ->toContain('Nothing was changed.')
        ->not->toContain('Ab1Ab1');
});

it('refuses to run as one of the four roles instead of the owner', function (): void {
    config([
        'database.connections.pgsql.password' => str_repeat('a1', 20),
        'database.connections.pgsql_migrator.password' => str_repeat('b1', 20),
        'database.connections.pgsql_platform.password' => str_repeat('c1', 20),
        'database.connections.pgsql_owner.username' => 'app',
    ]);

    expect(Artisan::call('db:provision-roles'))->toBe(1)
        ->and(Artisan::output())->toContain('database owner login is missing');
});

it('prints no password when the owner login is wrong', function (): void {
    config([
        'database.connections.pgsql.password' => str_repeat('a1', 20),
        'database.connections.pgsql_migrator.password' => str_repeat('b1', 20),
        'database.connections.pgsql_platform.password' => str_repeat('c1', 20),
        'database.connections.pgsql_owner.username' => 'nobody',
        'database.connections.pgsql_owner.password' => 'wrongownersecret',
    ]);
    DB::purge('pgsql_owner');

    expect(Artisan::call('db:provision-roles'))->toBe(1);
    expect($output = Artisan::output())->toContain('Cannot log in as the database owner')
        ->and($output)->not->toContain('wrongownersecret')->not->toContain('a1a1');
});
