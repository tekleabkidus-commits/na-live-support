<?php

declare(strict_types=1);

namespace App\Domain\Reports\Store;

use App\Domain\Reports\Support\Cast;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** The few things a company's report store remembers about itself: how far it is, the badge, the closed months. */
final class ReportState
{
    public function __construct(private readonly TenantContext $context) {}

    /** @return array<string, mixed> */
    public function get(string $key): array
    {
        return Cast::map(DB::table('report_state')->where('tenant_id', $this->context->tenantId())->where('key', $key)->value('value'));
    }

    /** @param array<string, mixed> $value */
    public function put(string $key, array $value): void
    {
        DB::statement(
            'INSERT INTO report_state (id, tenant_id, key, value, updated_at) VALUES (?, ?, ?, ?::jsonb, clock_timestamp())
             ON CONFLICT (tenant_id, key) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at',
            [(string) Str::uuid7(), $this->context->tenantId(), $key, json_encode((object) $value, JSON_THROW_ON_ERROR)],
        );
    }

    public function forget(string $key): void
    {
        DB::table('report_state')->where('tenant_id', $this->context->tenantId())->where('key', $key)->delete();
    }
}
