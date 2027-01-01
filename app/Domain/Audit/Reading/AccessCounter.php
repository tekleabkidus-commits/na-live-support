<?php

declare(strict_types=1);

namespace App\Domain\Audit\Reading;

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Who read high-visibility entries (Doc 17 FR-06, SEC-02): counted per person and day, and told
 * once a day as one entry, because an entry per row read would make the log grow by being read.
 */
final class AccessCounter
{
    public function __construct(private readonly TenantContext $context) {}

    public function count(string $userId, int $highEntries, ?string $oldestDay): void
    {
        if ($highEntries === 0) {
            return;
        }
        DB::insert("
            INSERT INTO audit_access_counts (tenant_id, user_id, day, high_entries, requests, oldest_day)
            VALUES (?, ?, (now() AT TIME ZONE 'UTC')::date, ?, 1, ?)
            ON CONFLICT (tenant_id, user_id, day) DO UPDATE SET high_entries = audit_access_counts.high_entries + excluded.high_entries,
                requests = audit_access_counts.requests + 1, oldest_day = least(audit_access_counts.oldest_day, excluded.oldest_day), summarized_at = NULL",
            [$this->context->tenantId(), $userId, $highEntries, $oldestDay]);
    }
}
