<?php

declare(strict_types=1);

namespace App\Domain\Reports\Store;

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Facts are kept as long as the events they were made of, 13 months; the buckets stay for ever. Two kinds are kept longer:
 * a ticket that is still open and an API key that is still asleep are listed however old they are.
 */
final class Pruner
{
    private const STATES = ['ticket.open', 'token.asleep'];

    private const AT_ONCE = 5000;

    public function __construct(private readonly TenantContext $context, private readonly ReportClock $clock) {}

    public function prune(): int
    {
        $gone = 0;
        do {
            $n = DB::affectingStatement("DELETE FROM report_facts WHERE id IN (SELECT id FROM report_facts WHERE tenant_id = ? AND occurred_at < 'epoch'::timestamptz + ? * interval '1 microsecond' AND NOT (fact = ANY(?::text[])) LIMIT ?)",
                [$this->context->tenantId(), $this->clock->historyBeginsUs(), '{'.implode(',', self::STATES).'}', self::AT_ONCE]);
            $gone += $n;
        } while ($n === self::AT_ONCE);

        return $gone;
    }
}
