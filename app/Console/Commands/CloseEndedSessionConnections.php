<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Auth\Sessions\SessionRegistry;
use App\Support\Auth\Sessions\SessionRevoker;
use App\Support\Realtime\LiveConnections;
use Illuminate\Console\Command;

/**
 * Doc 02 FR-11/FR-12, Doc 07 SEC-01: nobody stays on a live connection without a session.
 *
 * A session that is revoked, or that a request finds expired, closes its connection at once.
 * A session that simply runs out (an unattended page asks for nothing) has no such moment, so
 * the WebSocket server is asked who is connected, and whoever has no session left is cut.
 */
final class CloseEndedSessionConnections extends Command
{
    protected $signature = 'auth:close-ended-connections';

    protected $description = 'Close the live connections of staff who no longer have a session (Doc 02 FR-11, Doc 07 SEC-01)';

    public function handle(LiveConnections $live, SessionRegistry $sessions, SessionRevoker $revoker): int
    {
        $closed = 0;
        foreach ($live->connected() as $person) {
            if ($sessions->liveSessionsFor($person['tenant_id'], $person['user_id']) === []) {
                $revoker->closeSockets($person['tenant_id'], $person['user_id']);
                $closed++;
            }
        }
        $this->info(sprintf('connections closed for %d user(s) without a session', $closed));

        return self::SUCCESS;
    }
}
