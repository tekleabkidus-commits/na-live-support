<?php

declare(strict_types=1);

namespace App\Support\Database;

use Illuminate\Database\Connectors\PostgresConnector;
use PDO;
use RuntimeException;

/**
 * Refuses the two database logins that would switch tenant isolation off without a
 * single error (N-01, ADR 0003, ADR 0027). A managed host makes both easy to get:
 *
 *   1. The connection pooler. Behind it, "session" state belongs to whichever server
 *      connection the pooler hands out: `app.tenant_id` (RlsSession) and the lanes'
 *      advisory locks (ADR 0024) would leak between unrelated clients.
 *   2. The database OWNER as the application login — the login such a host puts in
 *      DB_USERNAME by default. It bypasses row security, so every tenant would see
 *      every other tenant's data and every page would look perfectly normal.
 *
 * Here, not in a ConnectionEstablished listener: that event fires before the lazy PDO
 * exists and not on reconnect. This runs once per physical connection, everywhere — no
 * environment carve-out (SEC-01).
 */
final class GuardedPostgresConnector extends PostgresConnector
{
    /** The one connection that serves tenants. */
    private const TENANT_CONNECTION = 'pgsql';

    /** @param  array<array-key, mixed>  $config */
    public function connect(array $config): PDO
    {
        $host = is_string($config['host'] ?? null) ? $config['host'] : '';

        if (self::isPooler($host)) {
            throw new RuntimeException('DB_HOST is a connection pooler address. Use the direct address (without "-pooler"): tenant isolation and message ordering need a real database session (ADR 0027).');
        }

        $pdo = parent::connect($config);

        if (($config['name'] ?? null) === self::TENANT_CONNECTION && $this->escapesIsolation($pdo)) {
            throw new RuntimeException('The application database login can bypass tenant isolation. Set DB_APP_USERNAME and DB_APP_PASSWORD to the restricted "app" login (ADR 0027).');
        }

        // Seconds for one query. Only `ops:doctor` (App\Support\Operations\Limits) and the check at
        // the start of each program (App\Support\Rbac\CatalogBootCheck) set it.
        if (is_int($config['statement_timeout'] ?? null)) {
            $pdo->exec('SET statement_timeout TO '.$config['statement_timeout'] * 1000);
        }

        return $pdo;
    }

    /**
     * The time limits of the line (ADR 0052), for every connection that is built here. They are the client library's
     * own words, so they belong into its text.
     *
     * @param  array<array-key, mixed>  $config
     */
    protected function getDsn(array $config): string
    {
        $line = self::line(...);

        return parent::getDsn($config).sprintf(
            ';keepalives=1;keepalives_idle=%d;keepalives_interval=%d;keepalives_count=%d;tcp_user_timeout=%d',
            $line('keepalive_idle'), $line('keepalive_interval'), $line('keepalive_count'), $line('unconfirmed') * 1000,
        );
    }

    /**
     * The limit for opening a connection cannot stand in that text: PDO writes its own (30 seconds) behind it, and the
     * last one counts. A connection that names a limit of its own keeps it (Limits, CatalogBootCheck).
     *
     * @param  array<array-key, mixed>  $config
     * @return array<array-key, mixed>
     */
    public function getOptions(array $config): array
    {
        return parent::getOptions($config) + [PDO::ATTR_TIMEOUT => self::line('connect')];
    }

    private static function line(string $what): int
    {
        return config()->integer("database.postgres_line.{$what}");
    }

    public static function isPooler(string $host): bool
    {
        return preg_match('/-pooler(\.|$)/i', $host) === 1;
    }

    private function escapesIsolation(PDO $pdo): bool
    {
        $statement = $pdo->query('SELECT rolsuper OR rolbypassrls OR rolcreaterole FROM pg_roles WHERE rolname = current_user');

        return $statement === false || $statement->fetchColumn() !== false;
    }
}
