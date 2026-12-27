<?php

declare(strict_types=1);

use App\Support\Database\RoleProvisioner;
use App\Support\Database\RoleProvisioningFailed;

/*
| ADR 0027 — the four roles on a managed Postgres.
|
| A managed host's shape is rebuilt here for real: a NON-superuser owner login
| (CREATEROLE, CREATEDB, BYPASSRLS), its own empty database, and prefixed role names so
| the suite's real roles are never touched. The result is then compared with what
| docker/postgres/init/01-roles.sql made in this same server.
*/

const SIM = 'roletest_';
const SIM_DB = 'roletest_managed_test';

function superuser(string $database = 'postgres'): PDO
{
    return roleTestPdo('postgres', 'postgres_local_password', $database);
}

function roleTestPdo(string $user, string $password, string $database = SIM_DB): PDO
{
    return new PDO(sprintf(
        'pgsql:host=%s;port=%s;dbname=%s',
        config()->string('database.connections.pgsql.host'),
        config()->string('database.connections.pgsql.port'),
        $database,
    ), $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_NUM]);
}

/** @return array{migrator: string, app: string, platform_admin: string} */
function rolePasswords(string $seed = 'a'): array
{
    return [
        'migrator' => str_repeat($seed.'1', 20),
        'app' => str_repeat($seed.'2', 20),
        'platform_admin' => str_repeat($seed.'3', 20),
    ];
}

function dropRoleTestLeftovers(): void
{
    $super = superuser();
    $super->exec('DROP DATABASE IF EXISTS '.SIM_DB.' WITH (FORCE)');
    // key_resolver's membership goes with migrator; the owner goes last (it is the grantor).
    foreach (['app', 'platform_admin', 'migrator', 'key_resolver', 'owner'] as $role) {
        $super->exec('DROP ROLE IF EXISTS '.SIM.$role);
    }
}

/** What isolation depends on, read from the catalogs, with the test prefix removed. */
function roleFacts(PDO $pdo, string $prefix): array
{
    $strip = static fn (array $rows): array => array_map(
        static fn (array $row): array => array_map(static fn (mixed $v): mixed => is_string($v) ? str_replace($prefix === '' ? "\0" : $prefix, '', $v) : $v, $row),
        $rows,
    );
    $in = "'".implode("','", array_map(static fn (string $r): string => $prefix.$r, ['migrator', 'app', 'platform_admin', 'key_resolver']))."'";
    $all = static fn (string $sql): array => $strip($pdo->query($sql)->fetchAll());

    $sorted = $all("SELECT defaclobjtype::text, pg_get_userbyid(defaclrole)::text, a::text FROM pg_default_acl, unnest(defaclacl) a WHERE defaclnamespace IN (0, 'public'::regnamespace)");
    sort($sorted);
    $schema = $all("SELECT a::text FROM pg_namespace, unnest(nspacl) a WHERE nspname = 'public'");
    sort($schema);

    $roles = $all("SELECT rolname::text, rolsuper, rolcanlogin, rolcreatedb, rolcreaterole, rolreplication, rolbypassrls FROM pg_roles WHERE rolname IN ({$in})");
    sort($roles);

    $can = $all("SELECT r.rolname::text, has_database_privilege(r.oid, current_database(), 'CONNECT'), has_database_privilege(r.oid, current_database(), 'CREATE') FROM pg_roles r WHERE rolname IN ({$in})");
    sort($can);

    return [
        'roles' => $roles,
        'membership' => $all("SELECT pg_get_userbyid(roleid)::text, pg_get_userbyid(member)::text, admin_option, inherit_option, set_option FROM pg_auth_members WHERE pg_get_userbyid(member) IN ({$in})"),
        'schema owner' => $all("SELECT pg_get_userbyid(nspowner)::text FROM pg_namespace WHERE nspname = 'public'"),
        'schema grants' => $schema,
        'default grants' => $sorted,
        'database' => $can,
        'vector' => $all("SELECT count(*) FROM pg_extension WHERE extname = 'vector'"),
    ];
}

beforeEach(function (): void {
    dropRoleTestLeftovers();
    $super = superuser();
    $super->exec('CREATE ROLE '.SIM."owner LOGIN PASSWORD 'ownerpassword' NOSUPERUSER CREATEDB CREATEROLE BYPASSRLS");
    $super->exec('CREATE DATABASE '.SIM_DB.' OWNER '.SIM.'owner');
    // The managed host lets its owner install vector; plain Docker needs a superuser.
    superuser(SIM_DB)->exec('CREATE EXTENSION vector');
});

afterEach(fn () => dropRoleTestLeftovers());

it('gives a managed database exactly what 01-roles.sql gives the Docker one', function (): void {
    (new RoleProvisioner(roleTestPdo(SIM.'owner', 'ownerpassword'), SIM))->provision(rolePasswords());

    expect(roleFacts(superuser(SIM_DB), SIM))->toEqual(roleFacts(superuser('na_live_support_test'), ''));
});

it('can be run again, and the second run changes the passwords', function (): void {
    $run = static fn (string $seed) => (new RoleProvisioner(roleTestPdo(SIM.'owner', 'ownerpassword'), SIM))->provision(rolePasswords($seed));
    $run('a');
    $before = roleFacts(superuser(SIM_DB), SIM);
    superuser()->exec('ALTER ROLE '.SIM.'app BYPASSRLS'); // damage, which a repeat must repair
    $run('b');

    expect(roleFacts(superuser(SIM_DB), SIM))->toEqual($before);
    foreach (rolePasswords('b') as $role => $password) {
        expect(roleTestPdo(SIM.$role, $password)->query('SELECT current_user::text')->fetchColumn())->toBe(SIM.$role);
    }
    expect(static fn () => roleTestPdo(SIM.'app', rolePasswords('a')['app']))->toThrow(PDOException::class);
});

it('makes row security real: app sees its own tenant only, and cannot switch it off', function (): void {
    (new RoleProvisioner(roleTestPdo(SIM.'owner', 'ownerpassword'), SIM))->provision(rolePasswords());

    $migrator = roleTestPdo(SIM.'migrator', rolePasswords()['migrator']);
    $migrator->exec("CREATE TABLE notes (tenant text, body text);
        ALTER TABLE notes ENABLE ROW LEVEL SECURITY; ALTER TABLE notes FORCE ROW LEVEL SECURITY;
        CREATE POLICY t ON notes USING (tenant = current_setting('app.tenant_id'));");
    roleTestPdo(SIM.'platform_admin', rolePasswords()['platform_admin'])->exec("INSERT INTO notes VALUES ('one', 'x'), ('two', 'y')");

    $app = roleTestPdo(SIM.'app', rolePasswords()['app']);
    $app->exec("SET app.tenant_id = 'one'");

    expect($app->query('SELECT tenant FROM notes')->fetchAll())->toBe([['one']])
        ->and(static fn () => $app->exec('ALTER TABLE notes DISABLE ROW LEVEL SECURITY'))->toThrow(PDOException::class);
});

it('leaves nothing behind when a step fails, and says which step without any password', function (): void {
    // The owner lost the one power it needs for two of the four roles.
    superuser()->exec('ALTER ROLE '.SIM.'owner NOBYPASSRLS');

    try {
        (new RoleProvisioner(roleTestPdo(SIM.'owner', 'ownerpassword'), SIM))->provision(rolePasswords());
        test()->fail('it should have failed');
    } catch (RoleProvisioningFailed $e) {
        expect($e->step)->toBe('the four roles exist with the right powers')
            ->and($e->reason)->toBe('42501')
            ->and($e->getPrevious())->toBeNull();
        foreach (rolePasswords() as $password) {
            expect((string) $e)->not->toContain($password);
        }
    }

    expect(superuser()->query("SELECT count(*) FROM pg_roles WHERE rolname LIKE '".SIM."%' AND rolname <> '".SIM."owner'")->fetchColumn())->toBe(0);
});

it('refuses a database whose tables were made by another login', function (): void {
    roleTestPdo(SIM.'owner', 'ownerpassword')->exec('CREATE TABLE stray (id int)');

    expect(fn () => (new RoleProvisioner(roleTestPdo(SIM.'owner', 'ownerpassword'), SIM))->provision(rolePasswords()))
        ->toThrow(RoleProvisioningFailed::class, 'start with an empty database');
});
