<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\Database\GuardedPostgresConnector;
use App\Support\Database\RenewingPostgresConnection;
use App\Support\Tenancy\RlsSession;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\Events\RequestTerminated;
use Laravel\Octane\Events\TaskTerminated;
use Laravel\Octane\Events\TickTerminated;
use PDO;

/**
 * Wires tenancy into the framework lifecycle (Doc 01 T-05, R-01, EC-01).
 *
 * The interesting work here is all about Octane. In a classic PHP process the
 * process dies at the end of a request and every leak dies with it; under Octane
 * the container, the singletons and the database connections all survive, so
 * "cleanup" stops being hygiene and becomes an isolation control.
 *
 * Three mechanisms, deliberately overlapping:
 *
 *   1. TenantContext is `scoped()`, so Octane discards the instance at each
 *      request boundary. Even if everything below were deleted, a stale tenant id
 *      could not survive in the container.
 *   2. The RLS session variable is cleared on every terminate event — request,
 *      task and tick — when the session may name a company (RlsSession::mayName). The container reset in (1) does NOT clear it, because it
 *      lives in PostgreSQL on a connection Octane keeps open. This is R-01, the
 *      highest-rated risk in Doc 01, and it needs its own broom.
 *   3. On ConnectionEstablished the variable is re-applied if a tenant is
 *      currently bound. Without this a mid-request reconnect (idle timeout,
 *      failover, `pg_terminate_backend`) would drop the variable and every
 *      subsequent query in that request would fail — legitimate traffic dying
 *      because the safety mechanism worked correctly on the wrong occasion.
 *
 * Cleanup is registered for tasks and ticks, not only requests, because Octane
 * concurrent tasks and the tick timer run on the same worker and the same pooled
 * connections. A tick that touched tenant data and did not clean up would hand
 * its tenant to the next unrelated request.
 */
final class TenancyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // scoped(), never singleton() — see (1) above.
        $this->app->scoped(TenantContext::class);

        // ONE object for the whole process, made here and not at its first use: it remembers what
        // was written on a connection, and the connection lives longer than a web request. Made
        // inside a request, it would belong to that request's clone of the application only.
        $this->app->instance(RlsSession::class, new RlsSession);

        // Every physical Postgres connection passes through the guard (ADR 0027).
        $this->app->bind('db.connector.pgsql', GuardedPostgresConnector::class);

        // ... and none of them starts a transaction on a session that is dead (ADR 0052).
        Connection::resolverFor('pgsql', static fn (Closure|PDO $pdo, string $database, string $prefix, array $config): Connection => new RenewingPostgresConnection($pdo, $database, $prefix, $config));
    }

    public function boot(): void
    {
        $ignored = config()->string('database.postgres_line_ignored');
        if ($ignored !== '') {
            Log::warning("The defaults count (ADR 0052), because these settings hold no number that can be used: {$ignored}");
        }
        $this->reapplyOnReconnect();
        $this->clearAtOctaneBoundaries();
    }

    /**
     * Mechanism (3): a new physical connection starts with no session variable.
     */
    private function reapplyOnReconnect(): void
    {
        Event::listen(function (ConnectionEstablished $event): void {
            // Only the tenant-facing connection carries the variable. The
            // migrator and platform connections must NOT be given a tenant id:
            // the platform role bypasses RLS by design, and silently scoping it
            // would break the console in a way that looks like missing data.
            if ($event->connectionName !== 'pgsql') {
                return;
            }

            // app(), never $this->app: on a web worker $this->app is the application the worker
            // was started with, and the company is bound in the clone that serves the request.
            // $this->app would answer "nobody is bound", and the request would fail to its end
            // (tests/Isolation/OctaneWorkerTenantTest).
            $context = app(TenantContext::class);

            // NOTHING TO DO IF NO TENANT IS BOUND, and doing nothing is important.
            //
            // A brand-new connection has never had `app.tenant_id` set, so there is
            // nothing to clear — the variable is absent, and absent is the
            // fail-closed state: the strict `current_setting()` in every RLS policy
            // raises on it. Clearing it would be writing a value that already means
            // the same thing.
            //
            // The version that did clear it unconditionally cost an afternoon.
            // Issuing a statement from inside ConnectionEstablished makes EVERY new
            // connection require a working database round trip before the framework
            // can proceed — so `php artisan route:list`, `config:cache`, any build
            // or deploy step that boots the app without a reachable database, hangs
            // instead of running. It was found by route:list hanging on the host,
            // where the `postgres` hostname does not resolve, and it would have been
            // found in production by a deploy failing during a database blip.
            //
            // Re-applying for a BOUND tenant is different and stays: there the
            // variable genuinely must be restored, we are already mid-request with a
            // live database, and skipping it would break legitimate traffic after a
            // reconnect.
            if (! $context->isBound()) {
                return;
            }

            // This statement is the first use of the new connection: the framework
            // announces a connection it has PREPARED, not one it has opened. When the
            // database is away the statement fails, the framework prepares the next
            // connection and announces it again, from inside this listener. RlsSession
            // does not start a write inside a running one (RlsSession::apply), so
            // the caller gets the connection error, once. A connection that could not
            // be opened is dropped after it, so the next query comes through here again.
            app(RlsSession::class)->set($context->tenantId(), $event->connection);
        });
    }

    /**
     * Mechanism (2): scrub the database session at every Octane boundary.
     */
    private function clearAtOctaneBoundaries(): void
    {
        if (! class_exists(RequestTerminated::class)) {
            return;
        }

        // The end of a request, and the START of the next one: a request that fails once its answer is
        // on the way has no end event, and after its first piece Octane reports no error either
        // (tests/Isolation/OctaneWorkerTenantTest). What it left is gone before anything reads it.
        // At the start a session that may still name a company is given up, not emptied: that asks the
        // database nothing, and a request must not wait for a database that it does not use (/up). The
        // exception is a transaction that was left open: its ROLLBACK is sent and waited for (RlsSession::giveUp).
        Event::listen(RequestReceived::class, function (): void {
            $this->scrub(static fn (Connection $connection) => app(RlsSession::class)->giveUp($connection));
        });
        foreach ([RequestTerminated::class, TaskTerminated::class, TickTerminated::class] as $event) {
            Event::listen($event, function (): void {
                $this->scrub(static fn (Connection $connection) => app(RlsSession::class)->clear($connection));
            });
        }
    }

    /** @param  Closure(Connection): void  $clean */
    private function scrub(Closure $clean): void
    {
        // The clone that served the request, as above: its context is the one that is bound.
        $context = app(TenantContext::class);
        $context->clear();

        // Per-request audit counters (see AuditLogger::$recorded). Accumulating them across
        // requests would let one request's audit entry satisfy the next request's
        // `audit:` declaration.
        \App\Support\Audit\AuditLogger::resetRecordedCounts();

        // Only touch connections that already exist. Resolving one here just to
        // clear it would open a connection on every idle tick.
        foreach (app('db')->getConnections() as $name => $connection) {
            // No open session, or one that names nobody: nothing to clear. A request that asks no question
            // of the database must not wait for one either (the liveness page while the database is away).
            if ($name !== 'pgsql' || ! $connection->getRawPdo() instanceof PDO || ! app(RlsSession::class)->mayName($connection)) {
                continue;
            }

            try {
                $clean($connection);
            } catch (\Throwable) {
                // A connection that is already gone needs no clearing, and a
                // failure to scrub must not become the response the user sees.
                // The next ConnectionEstablished will set it correctly.
            }
        }
    }
}
