<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Pdo\Mysql;

/*
| The time limits of a Redis connection, in seconds (ADR 0043): to open it, and for an answer.
| An empty value, zero, a negative number or a word is never taken as "a limit of zero", which
| Redis clients read as "no limit": the default counts.
*/
$redisTimeLimit = static function (string $setting, float $default): float {
    $seconds = (float) env($setting, $default);

    return $seconds > 0.0 ? $seconds : $default;
};
$redisConnectTimeout = $redisTimeLimit('REDIS_CONNECT_TIMEOUT', 10.0);
$redisReadTimeout = $redisTimeLimit('REDIS_READ_TIMEOUT', 60.0);

/*
| A time limit for the line to Postgres (ADR 0052), in whole seconds. The same rule: what is no whole number from 1 to
| the highest one is the default. The client library reads zero as "no limit" or "as the system does"; above the
| highest one no connection can be opened, or the limit is not sure to hold. TenancyServiceProvider names such a setting in the log.
*/
$postgresIgnored = [];
$postgresLimit = static function (string $setting, int $default, int $highest) use (&$postgresIgnored): int {
    $written = env($setting);
    if ($written === null || $written === '') {
        return $default;
    }
    $number = is_bool($written) ? false : filter_var($written, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $highest]]);
    if (! is_int($number)) {
        $postgresIgnored[] = $setting;
    }

    return is_int($number) ? $number : $default;
};

return [

    /*
    |--------------------------------------------------------------------------
    | Default Database Connection Name
    |--------------------------------------------------------------------------
    |
    | Here you may specify which of the database connections below you wish
    | to use as your default connection for database operations. This is
    | the connection which will be utilized unless another connection
    | is explicitly specified when you execute a query / statement.
    |
    */

    'default' => env('DB_CONNECTION', 'sqlite'),

    /*
    |--------------------------------------------------------------------------
    | Database Connections
    |--------------------------------------------------------------------------
    |
    | Below are all of the database connections defined for your application.
    | An example configuration is provided for each database system which
    | is supported by Laravel. You're free to add / remove connections.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | The line to Postgres
    |--------------------------------------------------------------------------
    |
    | App\Support\Database\GuardedPostgresConnector gives these to EVERY Postgres connection. A connection whose other
    | side is gone without a word is noticed after about 20 seconds. Three "are you there" in a row must stay without
    | an answer, so one lost packet, or a line that is broken for some seconds, cuts no query that takes its time. Keep
    | that room: the limit above the silence plus two times the interval.
    |
    */

    'postgres_line' => [
        'connect' => $postgresLimit('DB_CONNECT_TIMEOUT', 5, 2_147_483),         // to open a connection
        'unconfirmed' => $postgresLimit('DB_TCP_USER_TIMEOUT', 20, 2_147_483),   // nothing we sent is confirmed for so long
        'keepalive_idle' => $postgresLimit('DB_KEEPALIVES_IDLE', 5, 32_767),     // silence before the first "are you there"
        'keepalive_interval' => $postgresLimit('DB_KEEPALIVES_INTERVAL', 5, 32_767),
        'keepalive_count' => $postgresLimit('DB_KEEPALIVES_COUNT', 3, 127),
    ],
    'postgres_line_ignored' => implode(', ', $postgresIgnored),

    'connections' => [

        'sqlite' => [
            'driver' => 'sqlite',
            'url' => env('DB_URL'),
            'database' => env('DB_DATABASE', database_path('database.sqlite')),
            'prefix' => '',
            'foreign_key_constraints' => env('DB_FOREIGN_KEYS', true),
            'busy_timeout' => null,
            'journal_mode' => null,
            'synchronous' => null,
            'transaction_mode' => 'DEFERRED',
        ],

        'mysql' => [
            'driver' => 'mysql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                Mysql::ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        'mariadb' => [
            'driver' => 'mariadb',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'unix_socket' => env('DB_SOCKET', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
            'options' => extension_loaded('pdo_mysql') ? array_filter([
                Mysql::ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA'),
            ]) : [],
        ],

        'pgsql' => [
            'driver' => 'pgsql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'laravel'),
            // DB_APP_* first: a managed host puts the database OWNER in DB_USERNAME, and the
            // owner bypasses row security (ADR 0027; GuardedPostgresConnector refuses it).
            'username' => env('DB_APP_USERNAME', env('DB_USERNAME', 'root')),
            'password' => env('DB_APP_PASSWORD', env('DB_PASSWORD', '')),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => env('DB_SSLMODE', 'prefer'),
        ],

        /*
        |----------------------------------------------------------------------
        | THREE POSTGRES IDENTITIES, ONE CLUSTER (Doc 01 T-01/SEC-02, ADR 0003)
        |----------------------------------------------------------------------
        |
        | `pgsql`           — the application role. Everything that serves
        |                     traffic uses this. DML only; cannot own or ALTER a
        |                     table, so it cannot disable RLS.
        | `pgsql_migrator`  — the schema owner. DDL only: `php artisan migrate`
        |                     and partition maintenance. Never serves a request.
        | `pgsql_platform`  — platform_admin, the only RLS-bypassing role.
        |                     Reachable ONLY through PlatformConnection, which
        |                     throws if a TenantContext is bound (SEC-02).
        |
        | All three share host/port/database with `pgsql` deliberately: same
        | cluster, same data, different privileges. Do not "simplify" them into
        | one connection — the privilege separation IS the isolation guarantee
        | that NFR-01's second layer rests on.
        |
        */

        'pgsql_migrator' => [
            'driver' => 'pgsql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_MIGRATOR_USERNAME', 'migrator'),
            'password' => env('DB_MIGRATOR_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => env('DB_SSLMODE', 'prefer'),
        ],

        'pgsql_platform' => [
            'driver' => 'pgsql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_PLATFORM_USERNAME', 'platform_admin'),
            'password' => env('DB_PLATFORM_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => env('DB_SSLMODE', 'prefer'),
        ],

        // The login that CREATED the database, on a managed host only (ADR 0027).
        // `db:provision-roles` is its one user; nothing that serves traffic may name it.
        'pgsql_owner' => [
            'driver' => 'pgsql',
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_OWNER_USERNAME', env('DB_USERNAME', '')),
            'password' => env('DB_OWNER_PASSWORD', env('DB_PASSWORD', '')),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => 'public',
            'sslmode' => env('DB_SSLMODE', 'prefer'),
        ],

        'sqlsrv' => [
            'driver' => 'sqlsrv',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', 'localhost'),
            'port' => env('DB_PORT', '1433'),
            'database' => env('DB_DATABASE', 'laravel'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8'),
            'prefix' => '',
            'prefix_indexes' => true,
            // 'encrypt' => env('DB_ENCRYPT', 'yes'),
            // 'trust_server_certificate' => env('DB_TRUST_SERVER_CERTIFICATE', 'false'),
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Migration Repository Table
    |--------------------------------------------------------------------------
    |
    | This table keeps track of all the migrations that have already run for
    | your application. Using this information, we can determine which of
    | the migrations on disk haven't actually been run on the database.
    |
    */

    'migrations' => [
        'table' => 'migrations',
        'update_date_on_publish' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Redis Databases
    |--------------------------------------------------------------------------
    |
    | Redis is an open source, fast, and advanced key-value store that also
    | provides a richer body of commands than a typical key-value system
    | such as Memcached. You may define your connection settings here.
    |
    */

    'redis' => [

        'client' => env('REDIS_CLIENT', 'phpredis'),

        'options' => [
            'cluster' => env('REDIS_CLUSTER', 'redis'),
            'prefix' => env('REDIS_PREFIX', Str::slug((string) env('APP_NAME', 'laravel')).'-database-'),
            'persistent' => env('REDIS_PERSISTENT', false),
        ],

        /*
        |----------------------------------------------------------------------
        | THE TWO-REDIS SPLIT IS PERMANENT (CLAUDE.md §3, Doc 18 BR-07)
        |----------------------------------------------------------------------
        |
        | `volatile`  — cache, presence, rate limits. Runs with
        |               maxmemory-policy=allkeys-lru and NO persistence: every
        |               key here is disposable and may be evicted at any time.
        | `durable`   — queues, outbox relay state, timers. Runs with
        |               appendonly=yes (AOF everysec): keys here are jobs and
        |               scheduled work that MUST survive restarts and must
        |               NEVER be evicted.
        |
        | Merging them is forbidden. On a single instance, cache pressure
        | triggers LRU eviction, and the evicted key can be a queued job or a
        | timer — silent, unrecoverable work loss. Conversely, giving the
        | cache AOF durability makes cache churn an fsync bottleneck. The two
        | workloads have opposite lifecycle contracts and therefore opposite
        | Redis configurations. Do not "simplify" this. (Eviction alerts on
        | the durable instance page immediately — Doc 18 FR-16.)
        |
        */

        /*
        | TIME LIMITS (ADR 0043). A connection is opened within `timeout` seconds or not
        | at all. Over TLS that includes the handshake, which the server itself must answer:
        | the limit is well above the few seconds a slow server must survive. An answer may take `read_timeout` seconds: a full minute, because a
        | server that is slow for some seconds is not dead, and a client that gives up on
        | it loses the work the server is still doing. The connection that broke without a
        | word is found by a PING with its own limit of one second, after a quiet time
        | (RenewingPhpRedisConnection). Nothing here waits on Redis in a blocking command
        | and the queue's block_for is not set (tests/Integration/RedisClientRenewsTest.php
        | holds both).
        */

        'volatile' => [
            'url' => env('REDIS_VOLATILE_URL'),
            'scheme' => env('REDIS_VOLATILE_SCHEME'), // `tls` on a managed Valkey (ADR 0028)
            'host' => env('REDIS_VOLATILE_HOST', '127.0.0.1'),
            'username' => env('REDIS_VOLATILE_USERNAME'),
            'password' => env('REDIS_VOLATILE_PASSWORD'),
            'port' => env('REDIS_VOLATILE_PORT', '6379'),
            'database' => '0',
            'timeout' => $redisConnectTimeout,
            'read_timeout' => $redisReadTimeout,
            'max_retries' => env('REDIS_MAX_RETRIES', 3),
            'backoff_algorithm' => env('REDIS_BACKOFF_ALGORITHM', 'decorrelated_jitter'),
            'backoff_base' => env('REDIS_BACKOFF_BASE', 100),
            'backoff_cap' => env('REDIS_BACKOFF_CAP', 1000),
        ],

        'durable' => [
            'url' => env('REDIS_DURABLE_URL'),
            'scheme' => env('REDIS_DURABLE_SCHEME'), // `tls` on a managed Valkey (ADR 0028)
            'host' => env('REDIS_DURABLE_HOST', '127.0.0.1'),
            'username' => env('REDIS_DURABLE_USERNAME'),
            'password' => env('REDIS_DURABLE_PASSWORD'),
            'port' => env('REDIS_DURABLE_PORT', '6380'),
            'database' => '0',
            'timeout' => $redisConnectTimeout,
            'read_timeout' => $redisReadTimeout,
            'max_retries' => env('REDIS_MAX_RETRIES', 3),
            'backoff_algorithm' => env('REDIS_BACKOFF_ALGORITHM', 'decorrelated_jitter'),
            'backoff_base' => env('REDIS_BACKOFF_BASE', 100),
            'backoff_cap' => env('REDIS_BACKOFF_CAP', 1000),
        ],

        // `default` intentionally aliases the volatile instance: any package
        // that blindly asks for the default Redis connection gets the cache
        // instance, where an unexpected key is an annoyance — never the
        // durable instance, where an unexpected eviction policy would be a
        // work-loss incident. Queue/outbox code must name `durable` explicitly.
        'default' => [
            'url' => env('REDIS_VOLATILE_URL'),
            'scheme' => env('REDIS_VOLATILE_SCHEME'), // `tls` on a managed Valkey (ADR 0028)
            'host' => env('REDIS_VOLATILE_HOST', '127.0.0.1'),
            'username' => env('REDIS_VOLATILE_USERNAME'),
            'password' => env('REDIS_VOLATILE_PASSWORD'),
            'port' => env('REDIS_VOLATILE_PORT', '6379'),
            'database' => '0',
            'timeout' => $redisConnectTimeout,
            'read_timeout' => $redisReadTimeout,
            'max_retries' => env('REDIS_MAX_RETRIES', 3),
            'backoff_algorithm' => env('REDIS_BACKOFF_ALGORITHM', 'decorrelated_jitter'),
            'backoff_base' => env('REDIS_BACKOFF_BASE', 100),
            'backoff_cap' => env('REDIS_BACKOFF_CAP', 1000),
        ],

    ],

];
