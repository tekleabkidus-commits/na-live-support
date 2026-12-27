<?php

declare(strict_types=1);

namespace App\Support\Database;

use Closure;
use PDO;
use PDOException;
use SensitiveParameter;

/**
 * docker/postgres/init/01-roles.sql for a managed Postgres, where nobody is superuser
 * (ADR 0003, ADR 0027). Same four roles, same grants; RoleProvisionerTest compares the
 * two results so they cannot drift apart.
 *
 * WHAT DIFFERS FROM THE SQL FILE, and only this:
 *   - It runs as the database OWNER (CREATEROLE + BYPASSRLS), so the owner first makes
 *     itself a member of `migrator` — Postgres 16+ lets a non-superuser hand objects
 *     over only to a role it belongs to.
 *   - It is repeatable, and it is ONE transaction: every step or none.
 *
 * PASSWORDS. The managed service refuses pre-hashed passwords, so the plain value must
 * travel in SQL (inside TLS). Therefore: a raw PDO, never the query builder (whose
 * exceptions and query log carry the SQL); the password statement is the LAST thing that
 * can fail, because a server logs the text of a failing statement; and a failure leaves
 * here as a step name and an SQLSTATE, with no previous exception attached.
 */
final class RoleProvisioner
{
    public const MIGRATOR = 'migrator';

    public const APP = 'app';

    public const PLATFORM = 'platform_admin';

    public const KEY_RESOLVER = 'key_resolver';

    private string $step = 'start';

    /** @param  string  $prefix  tests only: lets a second set of roles live beside the real ones */
    public function __construct(
        private readonly PDO $owner,
        private readonly string $prefix = '',
    ) {
        $this->owner->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    /**
     * @param  array{migrator: string, app: string, platform_admin: string}  $passwords
     * @param  (Closure(string): void)|null  $report  called with each finished step
     *
     * @throws RoleProvisioningFailed
     */
    public function provision(#[SensitiveParameter] array $passwords, ?Closure $report = null): void
    {
        [$migrator, $app, $platform, $resolver] = array_map(
            fn (string $role): string => $this->identifier($this->prefix.$role),
            [self::MIGRATOR, self::APP, self::PLATFORM, self::KEY_RESOLVER],
        );

        $steps = [
            'the server is Postgres 16 or newer' => fn () => $this->requireVersion(),
            'the four roles exist with the right powers' => function (): void {
                $this->role(self::MIGRATOR, login: true, bypassRls: false);
                $this->role(self::APP, login: true, bypassRls: false);
                $this->role(self::PLATFORM, login: true, bypassRls: true);
                $this->role(self::KEY_RESOLVER, login: false, bypassRls: true);
            },
            'the owner may act for migrator' => function () use ($migrator): void {
                if (! $this->isTrue('SELECT rolsuper FROM pg_roles WHERE rolname = current_user')) {
                    $this->run("GRANT {$migrator} TO CURRENT_USER WITH INHERIT TRUE, SET TRUE");
                }
            },
            'the schema belongs to migrator' => function () use ($migrator, $app, $platform, $resolver): void {
                $database = $this->identifier($this->text('SELECT current_database()'));

                $this->run("GRANT {$resolver} TO {$migrator}");
                $this->run("GRANT CREATE ON DATABASE {$database} TO {$migrator}");
                $this->run("GRANT CONNECT ON DATABASE {$database} TO {$app}, {$platform}");
                $this->run("ALTER SCHEMA public OWNER TO {$migrator}");
                $this->run('REVOKE ALL ON SCHEMA public FROM PUBLIC');
                $this->run("GRANT USAGE ON SCHEMA public TO {$app}, {$platform}, {$resolver}");
                $this->run("GRANT CREATE ON SCHEMA public TO {$resolver}");
            },
            'future tables get the right permissions' => function () use ($migrator, $app, $platform): void {
                $defaults = "ALTER DEFAULT PRIVILEGES FOR ROLE {$migrator} IN SCHEMA public ";

                $this->run($defaults."GRANT SELECT, INSERT, UPDATE, DELETE ON TABLES TO {$app}");
                $this->run($defaults."GRANT USAGE, SELECT ON SEQUENCES TO {$app}");
                $this->run($defaults."GRANT ALL ON TABLES TO {$platform}");
                $this->run($defaults."GRANT ALL ON SEQUENCES TO {$platform}");
                $this->run($defaults.'REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC');
            },
            'the vector extension is installed' => fn () => $this->run('CREATE EXTENSION IF NOT EXISTS vector'),
            'no table belongs to another login' => fn () => $this->requireOwnedByMigrator(),
            'passwords are set' => function () use ($passwords, $migrator, $app, $platform): void {
                foreach ([[$migrator, self::MIGRATOR], [$app, self::APP], [$platform, self::PLATFORM]] as [$role, $key]) {
                    $this->run("ALTER ROLE {$role} PASSWORD ".$this->owner->quote($passwords[$key]));
                }
            },
        ];

        try {
            $this->step = 'open a transaction';
            $this->owner->beginTransaction();

            foreach ($steps as $name => $action) {
                $this->step = $name;
                $action();
                $report?->__invoke($name);
            }

            $this->step = 'save everything';
            $this->owner->commit();
        } catch (PDOException $e) {
            // The driver's message can quote the statement, and a statement can hold a
            // password. Only the five-character SQLSTATE leaves; no `previous`.
            $state = (string) $e->getCode();
            $this->rollBack();

            throw new RoleProvisioningFailed($this->step, preg_match('/^[0-9A-Z]{5}$/', $state) === 1 ? $state : 'no code');
        } catch (RoleProvisioningFailed $e) {
            $this->rollBack();

            throw $e;
        }
    }

    private function role(string $role, bool $login, bool $bypassRls): void
    {
        $name = $this->prefix.$role;
        $wanted = ($login ? 'LOGIN' : 'NOLOGIN').' NOCREATEDB NOCREATEROLE '.($bypassRls ? 'BYPASSRLS' : 'NOBYPASSRLS');
        $statement = $this->owner->prepare('SELECT rolsuper FROM pg_roles WHERE rolname = ?');
        $statement->execute([$name]);
        $existing = $statement->fetchColumn();

        if ($statement->rowCount() === 0) {
            $this->run('CREATE ROLE '.$this->identifier($name).' '.$wanted);

            return;
        }

        if ($existing === true) {
            throw new RoleProvisioningFailed($this->step, "the role \"{$name}\" already exists and is a superuser");
        }

        $this->run('ALTER ROLE '.$this->identifier($name).' '.$wanted);
    }

    private function requireVersion(): void
    {
        if ((int) $this->text('SHOW server_version_num') < 160000) {
            throw new RoleProvisioningFailed($this->step, 'this server is older');
        }
    }

    /**
     * A table created by the owner login would escape everything above: `app` could not
     * read it, and `migrator` could not alter it.
     */
    private function requireOwnedByMigrator(): void
    {
        $statement = $this->owner->prepare(
            "SELECT count(*)::text FROM pg_class c
              WHERE c.relnamespace = 'public'::regnamespace AND c.relkind IN ('r', 'p', 'S', 'v', 'm')
                AND pg_get_userbyid(c.relowner) <> ?
                AND NOT EXISTS (SELECT 1 FROM pg_depend d WHERE d.objid = c.oid AND d.deptype = 'e')",
        );
        $statement->execute([$this->prefix.self::MIGRATOR]);
        $strangers = $statement->fetchColumn();

        if ($strangers !== '0') {
            throw new RoleProvisioningFailed(
                $this->step,
                (is_string($strangers) ? $strangers : 'some').' table(s) were created by another login; start with an empty database',
            );
        }
    }

    private function run(#[SensitiveParameter] string $sql): void
    {
        $this->owner->exec($sql);
    }

    private function text(string $sql): string
    {
        $statement = $this->owner->query($sql);
        $value = $statement === false ? '' : $statement->fetchColumn();

        return is_scalar($value) ? (string) $value : '';
    }

    private function isTrue(string $sql): bool
    {
        $statement = $this->owner->query($sql);

        return $statement !== false && $statement->fetchColumn() === true;
    }

    private function identifier(string $name): string
    {
        return '"'.str_replace('"', '""', $name).'"';
    }

    private function rollBack(): void
    {
        if ($this->owner->inTransaction()) {
            $this->owner->rollBack();
        }
    }
}
