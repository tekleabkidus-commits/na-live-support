<?php

declare(strict_types=1);

/*
| One application process whose database sits behind the test's forwarder
| (tests/Support/Network/tcp-relay.php), so the test can take the database away from THIS
| process only and give it back. The shared test database itself is never stopped.
|
|   php -d memory_limit=128M tests/Support/Database/reconnect-scene.php <port> <tenant-a> <tenant-b>
|
| The process does one step, prints one JSON line, and waits for a line on STDIN before the
| next step. The test changes the forwarder between the steps. All reads are made as the
| `app` role on the tenant connection: row level security decides what a read sees.
*/

require __DIR__.'/../../bootstrap.php';

[$port, $tenantA, $tenantB] = [(string) $argv[1], (string) $argv[2], (string) $argv[3]];

foreach (['DB_HOST' => '127.0.0.1', 'DB_PORT' => $port, 'LOG_CHANNEL' => 'stderr', 'LOG_STDERR_FORMATTER' => Monolog\Formatter\JsonFormatter::class] as $name => $value) {
    putenv("{$name}={$value}");
    $_ENV[$name] = $_SERVER[$name] = $value;
}

$app = require __DIR__.'/../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\Tenancy\ResolutionSource;
use App\Support\Tenancy\RlsSession;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

// Registered after the application's own listener: counts the connections that were prepared.
$prepared = 0;
Event::listen(function (ConnectionEstablished $event) use (&$prepared): void {
    $prepared += $event->connectionName === 'pgsql' ? 1 : 0;
});

$bind = static function (string $tenantId): void {
    // As App\Console\Concerns\ResolvesTenantOption and the job middleware do it.
    $context = app(TenantContext::class);
    $context->clear();
    $context->bind($tenantId, ResolutionSource::Console);
    app(RlsSession::class)->set($tenantId);
};

/** What a read of the tenants table sees, and the tenant the database session carries. */
$read = static function () use (&$prepared): array {
    $before = $prepared;
    try {
        return [
            'rows' => DB::connection('pgsql')->table('tenants')->orderBy('id')->pluck('id')->all(),
            'session' => DB::connection('pgsql')->selectOne("SELECT current_setting('app.tenant_id', true) AS v")->v,
        ];
    } catch (Throwable $e) {
        report($e);

        return [
            'error' => $e::class,
            'message' => mb_substr($e->getMessage(), 0, 300),
            'previous' => $e->getPrevious() !== null ? $e->getPrevious()::class : null,
            'prepared_connections' => $prepared - $before,
        ];
    }
};

$step = static function (string $name, array $result): void {
    echo json_encode(['step' => $name, 'peak_mb' => (int) round(memory_get_peak_usage(true) / 1048576)] + $result, JSON_THROW_ON_ERROR), "\n";
    fgets(STDIN);
};

$bind($tenantA);
$step('a-before', $read());          // the test now takes the database away, or cuts the connection
$changed = $read();
try {
    // A bind of its own while the database may be away: the write of the tenant itself fails.
    $bind($tenantA);
    $changed['bind'] = 'done';
} catch (Throwable $e) {
    $changed['bind'] = $e::class;
}
$step('a-after-the-change', $changed); // the test now gives the database back (if it was away)
$step('a-back', $read());

$bind($tenantB);
$step('b', $read());

app(RlsSession::class)->clear();
app(TenantContext::class)->clear();
$step('nobody', $read());
