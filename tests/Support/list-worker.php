<?php

declare(strict_types=1);

/*
 * A SECOND worker for tests/Feature/Inbox/OneLockPerTicketTest.php: a program of its own, with
 * its own database connection. It reads the given tickets again, `times` over, and ends.
 *
 *   php tests/Support/list-worker.php <tenant> <times> <ticket> [<ticket> …]
 *   php tests/Support/list-worker.php <tenant> 0 <ticket> <user>    the event "this user no longer follows the ticket"
 */

use App\Domain\Inbox\ReadModels\ListProjector;
use App\Support\Tenancy\ResolutionSource;
use App\Support\Tenancy\RlsSession;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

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
Queue::fake(); // the search job belongs to the real worker

for ($i = 0; $i < (int) $times; $i++) {
    foreach (array_slice($argv, 3) as $ticketId) {
        app(ListProjector::class)->recomputeTicket($ticketId);
    }
}
if ((int) $times === 0) {
    app(ListProjector::class)->applyEvent((object) [
        'id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'name' => 'ticket.follower_removed',
        'payload' => json_encode(['tenant_id' => $tenantId, 'ticket_id' => $argv[3], 'user_id' => $argv[4]], JSON_THROW_ON_ERROR),
    ]);
}
echo 'done';
