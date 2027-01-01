<?php

declare(strict_types=1);

namespace App\Domain\Reports\Sources;

use App\Domain\Reports\Store\Fact;
use App\Support\Cache\TenantCache;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * One UTC day of the platform's own upkeep: how often a right was refused (Doc 03 AC-01 counts them in the cache, per
 * UTC day) and how much was written to the audit log. The cache forgets, so the largest count that was ever seen stays.
 */
final class PlatformDayFacts implements FactSource
{
    public const TYPE = 'platform_day';

    public function __construct(private readonly TenantContext $context, private readonly TenantCache $cache) {}

    public function type(): string
    {
        return self::TYPE;
    }

    public function allIdsSql(): string
    {
        return "SELECT d::date::text FROM (SELECT id AS tenant_id, created_at FROM tenants) t,
                    generate_series(date_trunc('day', greatest(t.created_at, clock_timestamp() - interval '13 months'), 'UTC'), clock_timestamp(), interval '1 day') d WHERE t.tenant_id = ?";
    }

    public function within(): string
    {
        return " AND d < ?::timestamptz AND d >= ?::timestamptz - interval '1 day'";
    }

    public function facts(string $sourceId): array
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $sourceId) !== 1) {
            return [];
        }
        $us = (int) strtotime($sourceId.' 00:00:00 UTC') * 1_000_000;
        $counted = $this->cache->get('metrics:rbac_denied:'.$sourceId);
        $stored = DB::table('report_facts')->where('tenant_id', $this->context->tenantId())->where('source_type', self::TYPE)->where('source_id', $sourceId)->where('fact', 'rights.denied')->value('value');
        $denied = max(is_numeric($counted) ? (int) $counted : 0, is_numeric($stored) ? (int) $stored : 0);
        /** @var object{n: int|string} $audit */
        $audit = DB::selectOne("SELECT count(*) AS n FROM audit_log WHERE tenant_id = ? AND occurred_at >= (?::date)::timestamp AT TIME ZONE 'UTC' AND occurred_at < (?::date + 1)::timestamp AT TIME ZONE 'UTC'", [$this->context->tenantId(), $sourceId, $sourceId]);
        $facts = [];
        if ($denied > 0) {
            $facts[] = new Fact('rights.denied', $us, (float) $denied, refType: 'platform', refId: $sourceId);
        }
        if ((int) $audit->n > 0) {
            $facts[] = new Fact('audit.written', $us, (float) $audit->n, refType: 'platform', refId: $sourceId);
        }

        return $facts;
    }
}
