<?php

declare(strict_types=1);

namespace App\Domain\Audit\Reading;

use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Reads entries for one person (Doc 17 FR-06, FR-08, T-07, SEC-06).
 *
 * What a person may not see is left out HERE, in the question to the database, never afterwards:
 * an entry about responsible gaming that was fetched and then hidden would still show in counts,
 * pages and timings.
 *
 * @phpstan-import-type Filters from EntryFilters
 *
 * @phpstan-type Row object{id: string, occurred_at: string, action_key: string, visibility: string, entity: string, entity_id: string|null, object_label: string|null, secondary_objects: string|null, actor_type: string, actor_id: string|null, actor_label: string|null, on_behalf_of_type: string|null, on_behalf_of_id: string|null, on_behalf_of_label: string|null, payload: string, old: string|null, new: string|null, reason: string|null, ip: string|null, user_agent: string|null, correlation_id: string|null, corrects: string|null, schema_violation: bool}
 */
final class EntryQuery
{
    private const COLUMNS = "a.id, to_char(a.occurred_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') AS occurred_at, a.action_key, a.visibility, a.entity, a.entity_id, a.object_label, a.secondary_objects,
        a.actor_type, a.actor_id, a.actor_label, a.on_behalf_of_type, a.on_behalf_of_id, a.on_behalf_of_label, a.payload, a.old, a.new, a.reason, host(a.ip) AS ip, a.user_agent, a.correlation_id, a.corrects, a.schema_violation";

    /** Counting stops here; the page says "1,000+". */
    public const COUNT_CAP = 1000;

    public function __construct(private readonly TenantContext $context) {}

    /**
     * @param  Filters  $filters
     * @return array{rows: list<Row>, next: string|null}
     */
    public function page(Reader $reader, array $filters, ?string $cursor, int $limit = 50): array
    {
        [$where, $bindings] = $this->visible($reader, $filters);
        if ($cursor !== null) {
            [$at, $id] = self::decode($cursor);
            $where .= ' AND (a.occurred_at, a.id) < (?::timestamptz, ?::uuid)';
            array_push($bindings, $at, $id);
        }
        /** @var list<Row> $rows */
        $rows = DB::select('SELECT '.self::COLUMNS." FROM audit_log a WHERE {$where} ORDER BY a.occurred_at DESC, a.id DESC LIMIT ?", [...$bindings, $limit + 1]);
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $last = end($rows);

        return ['rows' => $rows, 'next' => $more && $last !== false ? self::encode($last->occurred_at, $last->id) : null];
    }

    /** @return Row|null */
    public function one(Reader $reader, string $id): ?object
    {
        [$where, $bindings] = $this->visible($reader, []);
        /** @var Row|null $row */
        $row = DB::selectOne('SELECT '.self::COLUMNS." FROM audit_log a WHERE {$where} AND a.id = ?::uuid", [...$bindings, $id]);

        return $row;
    }

    /**
     * How many match, up to COUNT_CAP.
     *
     * @param  Filters  $filters
     */
    public function count(Reader $reader, array $filters, ?string $since = null): int
    {
        [$where, $bindings] = $this->visible($reader, $filters);
        if ($since !== null) {
            $where .= ' AND a.occurred_at > ?::timestamptz';
            $bindings[] = $since;
        }
        $count = DB::scalar("SELECT count(*) FROM (SELECT 1 FROM audit_log a WHERE {$where} LIMIT ".self::COUNT_CAP.') n', $bindings);

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * Everything one request touched, oldest first, and how many entries of it this person may not
     * see. Entries that are absent for them are not in that number either (D-6).
     *
     * @return array{rows: list<Row>, hidden: int}
     */
    public function trace(Reader $reader, string $traceId): array
    {
        [$where, $bindings] = $this->visible($reader, ['trace' => $traceId]);
        /** @var list<Row> $rows */
        $rows = DB::select('SELECT '.self::COLUMNS." FROM audit_log a WHERE {$where} ORDER BY a.occurred_at, a.id LIMIT 500", $bindings);

        [$known, $knownBindings] = $this->known($reader);
        $all = DB::scalar("SELECT count(*) FROM audit_log a WHERE {$known} AND a.correlation_id = ?::uuid", [...$knownBindings, $traceId]);

        return ['rows' => $rows, 'hidden' => max(0, (is_numeric($all) ? (int) $all : 0) - count($rows))];
    }

    /**
     * The conditions for what this person sees in full.
     *
     * @param  Filters  $filters
     * @return array{0: string, 1: list<mixed>}
     */
    public function visible(Reader $reader, array $filters): array
    {
        [$known, $knownBindings] = $this->known($reader);
        [$where, $bindings] = EntryFilters::sql($filters);

        return [$known.($reader->all ? '' : " AND a.visibility = 'standard'").' AND '.$where, [...$knownBindings, ...$bindings]];
    }

    /**
     * The conditions for what this person may know of at all.
     *
     * @return array{0: string, 1: list<mixed>}
     */
    public function known(Reader $reader): array
    {
        $absent = $reader->absent();

        return [
            'a.tenant_id = ?::uuid'.($absent === [] ? '' : ' AND a.action_key NOT IN ('.implode(',', array_fill(0, count($absent), '?')).')'),
            [$this->context->tenantId(), ...$absent],
        ];
    }

    /** @return non-empty-string */
    public static function columns(): string
    {
        return self::COLUMNS;
    }

    public static function encode(string $at, string $id): string
    {
        return rtrim(strtr(base64_encode($at.'|'.$id), '+/', '-_'), '=');
    }

    /** @return array{0: string, 1: string} */
    public static function decode(string $cursor): array
    {
        $plain = (string) base64_decode(strtr($cursor, '-_', '+/'), true);
        abort_unless(preg_match('/^(\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{6}Z)\|([0-9a-f-]{36})$/', $plain, $m) === 1, 422);

        return [$m[1], $m[2]];
    }
}
