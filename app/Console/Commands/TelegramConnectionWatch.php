<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Telegram\Connections\ConnectionAlerts;
use App\Support\Events\CausationTrace;
use App\Support\Events\EventPublisher;
use App\Support\Tenancy\TenantContext;
use App\Support\Tenancy\VisitsActiveTenants;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Doc 05 SEC-04: "pending connections never route messages (alert after 10 min)".
 *
 * Time passing is not an update from Telegram, so somebody has to look. Each wait rings once: the
 * event's causation id is made from the connection and the moment it began to wait, so nothing
 * has to be remembered in a column.
 */
final class TelegramConnectionWatch extends Command
{
    use VisitsActiveTenants;

    protected $signature = 'telegram:connection-watch';

    protected $description = 'Ring the bell for support accounts that wait too long for confirmation (Doc 05 SEC-04)';

    public function handle(): int
    {
        $rung = 0;
        $failed = $this->visitActiveTenants(
            'Doc 05 SEC-04 connection watch: tenants with an account nobody has confirmed',
            "SELECT tenant_id FROM telegram_business_connections WHERE state = 'pending' OR (state = 'paused' AND confirmed_at IS NULL)",
            function () use (&$rung): void {
                foreach (app(ConnectionAlerts::class)->overdueUnconfirmed() as $waiting) {
                    $rung += $this->ring($waiting->id, $waiting->connection_id, $waiting->since) ? 1 : 0;
                }
            },
        );

        $this->info(sprintf('%d account(s) newly reported as waiting for confirmation', $rung));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function ring(string $id, string $connectionId, string $since): bool
    {
        return DB::transaction(function () use ($id, $connectionId, $since): bool {
            // The lock makes seen() exact, and an admin may have confirmed it a moment ago.
            $still = DB::table('telegram_business_connections')->where('id', $id)->where('last_state_changed_at', $since)->lockForUpdate()->exists();
            $wait = CausationTrace::idFor('telegram-connection-waiting', $id, $since);
            if (! $still || CausationTrace::seen('telegram.connection.notified', $wait)) {
                return false;
            }

            app(EventPublisher::class)->publish('telegram.connection.notified', [
                'tenant_id' => app(TenantContext::class)->tenantId(),
                'connection_id' => $connectionId,
                'state' => 'pending',
                'delivery' => 'immediate',
            ], $wait);

            return true;
        });
    }
}
