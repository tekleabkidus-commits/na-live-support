<?php

declare(strict_types=1);

namespace App\Domain\Reports\Store;

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** The durable list of objects whose facts must be derived again. Naming one twice is naming it once. */
final class Touches
{
    public function __construct(private readonly TenantContext $context) {}

    /** @param list<array{0: string, 1: string}> $sources [type, id] */
    public function add(array $sources): void
    {
        $seen = [];
        foreach ($sources as [$type, $id]) {
            $seen[$type.'|'.$id] = ['id' => (string) Str::uuid7(), 'type' => $type, 'source' => $id];
        }
        ksort($seen); // one order for everybody: two writers never wait for each other
        foreach (array_chunk(array_values($seen), 1000) as $chunk) {
            DB::statement('INSERT INTO report_touches (id, tenant_id, source_type, source_id)
                 SELECT x.id, ?, x.type, x.source FROM jsonb_to_recordset(?::jsonb) AS x(id uuid, type text, source text)
                 ON CONFLICT (tenant_id, source_type, source_id) DO UPDATE SET failures = 0, retry_at = NULL',
                [$this->context->tenantId(), json_encode($chunk, JSON_THROW_ON_ERROR)]);
        }
    }

    /**
     * Every id an SQL query yields (one text column), without bringing them into PHP.
     *
     * @param  list<mixed>  $bindings
     */
    public function addWhere(string $type, string $sql, array $bindings): int
    {
        return DB::affectingStatement("INSERT INTO report_touches (id, tenant_id, source_type, source_id)
             SELECT gen_random_uuid(), ?, ?, q.id FROM ({$sql}) AS q(id) WHERE q.id IS NOT NULL ORDER BY q.id
             ON CONFLICT (tenant_id, source_type, source_id) DO UPDATE SET failures = 0, retry_at = NULL", [$this->context->tenantId(), $type, ...$bindings]);
    }

    /** @return list<object{id: string, source_type: string, source_id: string, failures: int}> locked for this transaction */
    public function take(int $limit): array
    {
        /** @var list<object{id: string, source_type: string, source_id: string, failures: int}> */
        return DB::select('SELECT id, source_type, source_id, failures FROM report_touches
             WHERE tenant_id = ? AND (retry_at IS NULL OR retry_at <= clock_timestamp()) ORDER BY seen_at, id LIMIT ? FOR UPDATE SKIP LOCKED', [$this->context->tenantId(), $limit]);
    }

    /** @param list<string> $ids */
    public function done(array $ids): void
    {
        DB::table('report_touches')->whereIn('id', $ids)->delete();
    }

    /** It could not be derived: try again later, less and less often. Nothing is dropped. */
    public function failed(string $id, int $failures): void
    {
        DB::update('UPDATE report_touches SET failures = ?, retry_at = clock_timestamp() + make_interval(secs => ?) WHERE id = ?', [min(30, $failures + 1), min(3600, 10 * 2 ** min(9, $failures)), $id]);
    }

    /** Seconds since the oldest open touch — the projection's own lag (NFR-03, FS-01). */
    public function lagSeconds(): int
    {
        /** @var object{lag: string|float|int|null} $row */
        $row = DB::selectOne('SELECT extract(epoch from clock_timestamp() - min(seen_at)) AS lag FROM report_touches WHERE tenant_id = ?', [$this->context->tenantId()]);

        return (int) floor((float) ($row->lag ?? 0));
    }

    /** Those that can be taken now; one that failed waits for its time. */
    public function ready(): int
    {
        return DB::table('report_touches')->where('tenant_id', $this->context->tenantId())->whereRaw('(retry_at IS NULL OR retry_at <= clock_timestamp())')->count();
    }

    public function waiting(): int
    {
        return DB::table('report_touches')->where('tenant_id', $this->context->tenantId())->count();
    }
}
