<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Database\GuardedPostgresConnector;
use App\Support\Database\RoleProvisioner;
use App\Support\Database\RoleProvisioningFailed;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Creates the four database roles on a managed Postgres (ADR 0027). Safe to run again:
 * a second run repairs anything missing and sets the passwords to the current values,
 * which is also how a password is changed.
 *
 * It has no options on purpose: a password typed on a command line stays in the history.
 * It never prints a password, a connection string or a database error message.
 */
final class DbProvisionRoles extends Command
{
    public const CONNECTION = 'pgsql_owner';

    private const MIN_PASSWORD = 32;

    protected $signature = 'db:provision-roles';

    protected $description = 'Create or repair the four database roles, using the database owner login (safe to repeat)';

    public function handle(): int
    {
        $problems = $this->problems();

        if ($problems !== []) {
            foreach ($problems as $problem) {
                $this->line('PROBLEM  '.$problem);
            }
            $this->line('Nothing was changed.');

            return self::FAILURE;
        }

        try {
            $owner = DB::connection(self::CONNECTION)->getPdo();
        } catch (Throwable $e) {
            $this->line('PROBLEM  Cannot log in as the database owner ('.class_basename($e).'). Check that the database is attached and running.');

            return self::FAILURE;
        }

        try {
            (new RoleProvisioner($owner))->provision([
                RoleProvisioner::MIGRATOR => $this->password('pgsql_migrator'),
                RoleProvisioner::APP => $this->password('pgsql'),
                RoleProvisioner::PLATFORM => $this->password('pgsql_platform'),
            ], fn (string $step) => $this->line('OK  '.$step));
        } catch (RoleProvisioningFailed $e) {
            $this->line("PROBLEM  This step failed: {$e->step} ({$e->reason}).");
            $this->line('Nothing was changed: all steps are saved together or not at all.');

            return self::FAILURE;
        } finally {
            DB::purge(self::CONNECTION);
        }

        // The proof that matters: each new login works, and is the login it claims to be.
        foreach (['pgsql_migrator' => RoleProvisioner::MIGRATOR, 'pgsql' => RoleProvisioner::APP, 'pgsql_platform' => RoleProvisioner::PLATFORM] as $connection => $role) {
            try {
                DB::purge($connection);
                $who = DB::connection($connection)->scalar('SELECT current_user::text');
            } catch (Throwable) {
                $who = null;
            }

            if ($who !== $role) {
                $this->line("PROBLEM  The role \"{$role}\" was created, but logging in with it does not work.");

                return self::FAILURE;
            }
            $this->line("OK  \"{$role}\" can log in");
        }

        $this->line('Done. The database roles are ready.');

        return self::SUCCESS;
    }

    /** @return list<string> everything wrong with the settings, in plain words, before anything is touched */
    private function problems(): array
    {
        $problems = [];
        $owner = config('database.connections.'.self::CONNECTION.'.username');

        if (is_string(config('database.connections.pgsql.url')) && config('database.connections.pgsql.url') !== '') {
            $problems[] = 'DB_URL is set. It would give every login the same name. Remove it and use DB_HOST.';
        }
        if (GuardedPostgresConnector::isPooler(config()->string('database.connections.pgsql.host'))) {
            $problems[] = 'DB_HOST is a connection pooler address. Use the direct address, without "-pooler".';
        }

        $seen = [];
        foreach ([
            'pgsql_migrator' => [RoleProvisioner::MIGRATOR, 'DB_MIGRATOR'],
            'pgsql' => [RoleProvisioner::APP, 'DB_APP'],
            'pgsql_platform' => [RoleProvisioner::PLATFORM, 'DB_PLATFORM'],
        ] as $connection => [$role, $setting]) {
            if (config("database.connections.{$connection}.username") !== $role) {
                // The migrations grant to these exact names.
                $problems[] = "{$setting}_USERNAME must be exactly \"{$role}\".";
            }

            $password = $this->password($connection);
            if (preg_match('/^[A-Za-z0-9]{'.self::MIN_PASSWORD.',}$/', $password) !== 1) {
                $problems[] = "{$setting}_PASSWORD must be at least ".self::MIN_PASSWORD.' characters, only letters and digits.';
            } elseif (in_array($password, $seen, true)) {
                $problems[] = "{$setting}_PASSWORD is the same as another one. Each login needs its own password.";
            }
            $seen[] = $password;
        }

        if ($problems === [] && in_array($owner, [RoleProvisioner::MIGRATOR, RoleProvisioner::APP, RoleProvisioner::PLATFORM, '', null], true)) {
            $problems[] = 'The database owner login is missing. This command needs the login that came with the database (DB_OWNER_USERNAME and DB_OWNER_PASSWORD, or DB_USERNAME and DB_PASSWORD).';
        }

        return $problems;
    }

    private function password(string $connection): string
    {
        $password = config("database.connections.{$connection}.password");

        return is_string($password) ? $password : '';
    }
}
