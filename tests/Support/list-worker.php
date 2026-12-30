<?php

declare(strict_types=1);

/*
 * A SECOND worker for tests/Feature/Inbox/OneLockPerTicketTest.php: a program of its own, with
 * its own database connection. It reads the given tickets again, `times` over, and ends.
 *
 *   php tests/Support/list-worker.php <tenant> <times> <ticket> [<ticket> …]
 */

use App\Domain\Inbox\ReadModels\ListProjector;
use App\Support\Tenancy\ResolutionSource;
use App\Support\Tenancy\RlsSession;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! str_ends_with(config()->string('database.connections.pgsql.database'), '_test')) {
    fwrite(STDERR, 'not the test database');
    exit(2);
}

[, $tenantId, $times] = $argv;
app(TenantContext::class)->bind($tenantId, ResolutionSource::Console);
app(RlsSession::class)->set($tenantId);

for ($i = 0; $i < (int) $times; $i++) {
    foreach (array_slice($argv, 3) as $ticketId) {
        app(ListProjector::class)->recomputeTicket($ticketId);
    }
}
echo 'done';
