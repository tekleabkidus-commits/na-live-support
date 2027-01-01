<?php

declare(strict_types=1);

namespace App\Domain\Reports\Store;

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Replaces the facts of one source object with the ones just derived (ADR 0065). Rows that did not change stay, so
 * a repeated event writes nothing. Answers which (fact, hour) buckets are no longer right.
 *
 * Facts older than the event history cannot be derived again (Doc 01 NFR-07: events live 13 months), so
 * `$keepBeforeUs` protects them from being taken away by a late touch.
 */
final class FactWriter
{
    public function __construct(private readonly TenantContext $context, private readonly ReportClock $clock) {}

    /**
     * @param  list<Fact>  $facts
     * @return list<array{fact: string, bucket: string}>
     */
    public function replace(string $sourceType, string $sourceId, array $facts, ?int $keepBeforeUs = null): array
    {
        $tenantId = $this->context->tenantId();
        $rows = array_map(static fn (Fact $fact): array => $fact->row(), $facts);
        if ($keepBeforeUs !== null) {
            $rows = array_values(array_filter($rows, static fn (array $row): bool => $row['at_us'] >= $keepBeforeUs));
        }

        /** @var list<object{id: string, row_hash: string, fact: string, bucket: string}> $have */
        $have = DB::select(
            'SELECT id, row_hash, fact, bucket FROM report_facts
              WHERE tenant_id = ? AND source_type = ? AND source_id = ?'
            .($keepBeforeUs === null ? '' : " AND occurred_at >= 'epoch'::timestamptz + {$keepBeforeUs} * interval '1 microsecond'"),
            [$tenantId, $sourceType, $sourceId],
        );
        /** @var array<string, list<object{id: string, row_hash: string, fact: string, bucket: string}>> $byHash */
        $byHash = [];
        foreach ($have as $row) {
            $byHash[$row->row_hash][] = $row;
        }

        $new = [];
        foreach ($rows as $row) {
            $hash = is_string($row['row_hash']) ? $row['row_hash'] : '';
            if (($byHash[$hash] ?? []) !== []) {
                array_pop($byHash[$hash]);

                continue;
            }
            $new[] = $row + ['id' => (string) Str::uuid7()];
        }

        $changed = [];
        $gone = array_merge([], ...array_values($byHash));
        if ($gone !== []) {
            foreach (array_chunk($gone, 500) as $chunk) {
                DB::table('report_facts')->whereIn('id', array_map(static fn (object $row): string => $row->id, $chunk))->delete();
            }
            foreach ($gone as $row) {
                $changed[$row->fact.'|'.$row->bucket] = ['fact' => $row->fact, 'bucket' => $row->bucket];
            }
        }

        foreach (array_chunk($new, 500) as $chunk) {
            /** @var list<object{fact: string, bucket: string}> $written */
            $written = DB::select(<<<'SQL'
                INSERT INTO report_facts (id, tenant_id, fact, source_type, source_id, occurred_at, bucket, value, department_id, queue_id,
                                          team_ids, agent_id, channel, language, priority, tags, rg, dims, ticket_id, conversation_id, ref_type, ref_id, row_hash)
                SELECT x.id, ?, x.fact, ?, ?, at.t, date_trunc('hour', at.t, ?), x.value, x.department_id, x.queue_id,
                       x.team_ids::uuid[], x.agent_id, x.channel, x.language, x.priority, x.tags::text[], x.rg, x.dims, x.ticket_id, x.conversation_id, x.ref_type, x.ref_id, x.row_hash
                  FROM jsonb_to_recordset(?::jsonb) AS x(id uuid, fact text, at_us bigint, value numeric, department_id uuid, queue_id uuid, team_ids text,
                       agent_id uuid, channel text, language text, priority text, tags text, rg boolean, dims jsonb, ticket_id uuid, conversation_id uuid, ref_type text, ref_id text, row_hash text)
                 CROSS JOIN LATERAL (SELECT 'epoch'::timestamptz + x.at_us * interval '1 microsecond' AS t) at
                RETURNING fact, bucket
                SQL, [$tenantId, $sourceType, $sourceId, $this->clock->timezone(), json_encode($chunk, JSON_THROW_ON_ERROR)]);
            foreach ($written as $row) {
                $changed[$row->fact.'|'.$row->bucket] = ['fact' => $row->fact, 'bucket' => $row->bucket];
            }
        }

        return array_values($changed);
    }
}
