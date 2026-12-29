<?php

declare(strict_types=1);

namespace App\Support\Operations;

use App\Support\Database\GuardedPostgresConnector;
use App\Support\Tenancy\PlatformActor;
use App\Support\Tenancy\PlatformConnection;
use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** The database half of `ops:doctor` (ADR 0027). It changes nothing: the one row it writes is taken back. */
final class DatabaseChecks
{
    /** Every column encrypted under APP_KEY: label => [table, column] (Doc 18 FR-27). */
    public const ENCRYPTED = [
        'Telegram bot tokens' => ['telegram_bots', 'bot_token'],
        'two-factor secrets' => ['users', 'two_factor_secret'],
        'webhook secrets' => ['webhook_credentials', 'hmac_secret'],
        'vault secrets' => ['vault_secrets', 'ciphertext'],
    ];

    public function __construct(private readonly Encrypter $encrypter) {}

    /** @return list<Check> */
    public function all(): array
    {
        return [
            new Check('database', $this->server(...), 'The database cannot be reached, or it refused the login. Check DB_HOST, DB_DATABASE, DB_APP_USERNAME and DB_APP_PASSWORD. If the logins do not exist yet, run: php artisan db:provision-roles'),
            new Check('saving to the database', $this->saving(...), 'Nothing can be saved. Look at the page of the database at its provider.'),
            new Check('database logins', $this->logins(...), 'One of the three database logins does not work. Run: php artisan db:provision-roles'),
            new Check('company separation', $this->rowSecurity(...), 'Could not read the row security settings. Check the database lines above.'),
            new Check('database updates', $this->migrations(...), 'The tables are missing. Run: php artisan migrate --force --database=pgsql_migrator'),
            new Check('stored secrets', $this->secrets(...), 'Could not read the stored secrets. Check the database lines above.'),
        ];
    }

    private function server(): string
    {
        $config = config()->array('database.connections.pgsql');
        if (($config['url'] ?? null) !== null && $config['url'] !== '') {
            throw Finding::problem('DB_URL is set. It overrides the separate logins, so remove it.');
        }
        $host = is_string($config['host'] ?? null) ? $config['host'] : '';
        if (GuardedPostgresConnector::isPooler($host)) {
            throw Finding::problem('DB_HOST is a connection pooler address. Use the direct address, the one without "-pooler".');
        }

        $major = intdiv((int) $this->text(DB::connection(), 'SHOW server_version_num'), 10000);
        if ($major !== 17) {
            throw Finding::problem("The database is Postgres {$major}. This platform is tested on Postgres 17.");
        }
        if (laravel_cloud() && ! $this->encrypted()) {
            throw Finding::problem('The connection to the database is not encrypted, or nothing guarantees that it is. Set DB_SSLMODE to "require".');
        }

        return 'Postgres 17 answers on a direct connection'.(laravel_cloud() ? ', encrypted' : '');
    }

    private function saving(): string
    {
        try {
            WriteProbe::run(WriteProbe::BIG);
        } catch (QueryException $e) {
            throw match ((string) $e->getCode()) {
                '25006' => Finding::problem('The database can only be read (read-only), so nothing can be saved. Usual causes: its storage is full, or its provider works on it. Look at the page of the database at the provider.'),
                '53100' => Finding::problem('The disk of the database is full, so nothing can be saved. Give the database more storage at its provider.'),
                default => $e,
            };
        }

        return 'works';
    }

    /**
     * Postgres is not a good witness here: a managed provider ends TLS in front of it, and then
     * pg_stat_ssl says "false" for a connection that is encrypted all the way to the provider.
     * Our own side is: with these modes the Postgres client library refuses to connect without
     * TLS, so an OPEN connection is an encrypted one. They mean nothing on a local socket.
     */
    private function encrypted(): bool
    {
        $connection = DB::connection();
        $connection->getPdo();
        $host = $connection->getConfig('host');

        if (in_array($connection->getConfig('sslmode'), ['require', 'verify-ca', 'verify-full'], true) && is_string($host) && $host !== '' && $host[0] !== '/') {
            return true;
        }

        return $this->text($connection, 'SELECT ssl::text FROM pg_stat_ssl WHERE pid = pg_backend_pid()') === 'true';
    }

    private function logins(): string
    {
        $flags = "SELECT rolname || ' ' || rolsuper::text || ' ' || rolbypassrls::text FROM pg_roles WHERE rolname = current_user";

        if ($this->text(DB::connection(), $flags) !== 'app false false') {
            throw Finding::problem('The application does not use the restricted "app" login. Set DB_APP_USERNAME and DB_APP_PASSWORD.');
        }
        if ($this->text(DB::connection('pgsql_migrator'), $flags) !== 'migrator false false') {
            throw Finding::problem('Table updates do not use the "migrator" login. Set DB_MIGRATOR_USERNAME and DB_MIGRATOR_PASSWORD.');
        }
        if ($this->platform(fn (Connection $db): string => $this->text($db, $flags)) !== 'platform_admin false true') {
            throw Finding::problem('The platform console does not use the "platform_admin" login. Set DB_PLATFORM_USERNAME and DB_PLATFORM_PASSWORD.');
        }

        return 'all three work, each with only its own rights';
    }

    private function rowSecurity(): string
    {
        $open = DB::select(<<<'SQL'
            SELECT c.relname, (c.relrowsecurity AND c.relforcerowsecurity AND EXISTS (SELECT 1 FROM pg_policy p WHERE p.polrelid = c.oid))::text AS closed
            FROM pg_class c JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'tenant_id' AND NOT a.attisdropped
            WHERE c.relkind IN ('r', 'p') AND NOT c.relispartition AND c.relnamespace = 'public'::regnamespace
            ORDER BY c.relname
            SQL);
        if ($open === []) {
            throw Finding::problem('There are no company tables yet. Run: php artisan migrate --force --database=pgsql_migrator');
        }

        $names = [];
        foreach ($open as $table) {
            if (is_object($table) && ($table->closed ?? null) !== 'true') {
                $names[] = is_string($table->relname ?? null) ? $table->relname : '?';
            }
        }
        if ($names !== []) {
            throw Finding::problem('STOP — do not take customers. These tables are not separated by company: '.implode(', ', $names));
        }

        return count($open).' tables, all separated by company inside the database';
    }

    private function migrations(): string
    {
        $files = array_map(static fn (string $file): string => basename($file, '.php'), glob(database_path('migrations/*.php')) ?: []);
        // Only the table owner may read this list; the application login may not.
        $ran = DB::connection('pgsql_migrator')->table('migrations')->pluck('migration')->all();
        $waiting = count(array_filter($files, static fn (string $file): bool => ! in_array($file, $ran, true)));

        if ($waiting > 0) {
            throw Finding::problem("{$waiting} update(s) have not run. Run: php artisan migrate --force --database=pgsql_migrator");
        }

        return count($files).' applied, none waiting';
    }

    /**
     * A database restored beside the wrong APP_KEY looks perfect and cannot send one
     * Telegram message. Counts only: never a value, never a row id.
     */
    private function secrets(): string
    {
        [$total, $unreadable] = $this->platform(function (Connection $db): array {
            $total = 0;
            $unreadable = [];

            foreach (self::ENCRYPTED as $label => [$table, $column]) {
                $bad = 0;
                foreach ($db->table($table)->whereNotNull($column)->orderBy($column)->select($column)->cursor() as $row) {
                    $total++;
                    $value = ((array) $row)[$column] ?? null;
                    try {
                        $this->encrypter->decrypt(is_string($value) ? $value : '', false);
                    } catch (DecryptException) {
                        $bad++;
                    }
                }
                if ($bad > 0) {
                    $unreadable[] = "{$bad} {$label}";
                }
            }

            return [$total, $unreadable];
        });

        if ($unreadable !== []) {
            throw Finding::problem('Cannot be read with the current APP_KEY: '.implode(', ', $unreadable).'. The database and APP_KEY do not belong together. Put the old APP_KEY back.');
        }

        return $total === 0 ? 'none stored yet' : "all {$total} can be read with the current APP_KEY";
    }

    /**
     * @template T
     *
     * @param  Closure(Connection): T  $read
     * @return T
     */
    private function platform(Closure $read): mixed
    {
        return PlatformConnection::run(
            PlatformActor::PlatformConsole,
            'ADR 0026: ops:doctor reads platform health',
            static fn (): mixed => $read(DB::connection(PlatformConnection::NAME)),
        );
    }

    private function text(Connection $connection, string $sql): string
    {
        $value = $connection->scalar($sql);

        return is_scalar($value) ? (string) $value : '';
    }
}
