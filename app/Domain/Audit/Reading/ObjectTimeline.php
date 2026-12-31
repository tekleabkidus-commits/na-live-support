<?php

declare(strict_types=1);

namespace App\Domain\Audit\Reading;

use App\Domain\Audit\Registry\AuditMatrix;
use App\Domain\Customers\Access\ScopedCustomer;
use App\Domain\Tickets\Storage\TicketScope;
use App\Support\Rbac\CapabilityMapProvider;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * The history of one object, for whoever may see the object (Doc 17 FR-07, BR-04): provenance for
 * all, the full trail for the few.
 *
 * Without audit.view a person gets the routine entries. A high-visibility entry is one line that
 * says "an entry needs additional permission": they learn that something happened, not what. An
 * entry about responsible gaming is not even that line for somebody who may not know of it.
 *
 * @phpstan-import-type Row from EntryQuery
 * @phpstan-import-type Entry from EntryPresenter
 */
final class ObjectTimeline
{
    /** kind of object => the permission that opens the object itself */
    public const DOORS = [
        'customer' => 'customers.view', 'ticket' => 'tickets.view', 'role' => 'admin.roles.view', 'user' => 'admin.users.view',
        'kb_article' => 'kb.articles.edit', 'tenant_setting' => 'settings.view',
    ];

    public function __construct(
        private readonly TenantContext $context,
        private readonly EntryQuery $entries,
        private readonly EntryPresenter $presenter,
        private readonly CapabilityMapProvider $maps,
        private readonly ScopedCustomer $customers,
        private readonly TicketScope $tickets,
    ) {}

    /**
     * @return array{entries: list<Entry|array{elided: true, at: string}>, next: string|null}
     */
    public function page(Reader $reader, string $type, string $id, ?string $cursor, int $limit = 20): array
    {
        $this->assertSees($reader, $type, $id);
        [$known, $bindings] = $this->entries->known($reader);
        [$about, $aboutBindings] = $this->about($type, $id);
        $where = "{$known} AND {$about}";
        array_push($bindings, ...$aboutBindings);
        if ($cursor !== null) {
            [$at, $before] = EntryQuery::decode($cursor);
            $where .= ' AND (a.occurred_at, a.id) < (?::timestamptz, ?::uuid)';
            array_push($bindings, $at, $before);
        }
        /** @var list<Row> $rows */
        $rows = DB::select('SELECT '.EntryQuery::columns()." FROM audit_log a WHERE {$where} ORDER BY a.occurred_at DESC, a.id DESC LIMIT ?", [...$bindings, $limit + 1]);
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $last = end($rows);

        return ['entries' => $this->elide($rows, $reader), 'next' => $more && $last !== false ? EntryQuery::encode($last->occurred_at, $last->id) : null];
    }

    /**
     * What else the request behind an entry of this object did, as far as this person may see it.
     *
     * @return array{entries: list<Entry>, hidden: int}
     */
    public function trace(Reader $reader, string $type, string $id, string $entryId): array
    {
        $this->assertSees($reader, $type, $id);
        [$known, $bindings] = $this->entries->known($reader);
        [$about, $aboutBindings] = $this->about($type, $id);
        $trace = DB::scalar("SELECT a.correlation_id FROM audit_log a WHERE {$known} AND {$about} AND a.id = ?::uuid AND a.visibility = 'standard'", [...$bindings, ...$aboutBindings, $entryId]);
        if (! is_string($trace)) {
            throw new ModelNotFoundException;
        }
        if ($reader->all) {
            $all = $this->entries->trace($reader, $trace);

            return ['entries' => $this->withoutTechnical($this->presenter->present($all['rows'], $reader), $reader), 'hidden' => $all['hidden']];
        }
        /** @var list<Row> $rows */
        $rows = DB::select('SELECT '.EntryQuery::columns()." FROM audit_log a WHERE {$known} AND {$about} AND a.visibility = 'standard' AND a.correlation_id = ?::uuid ORDER BY a.occurred_at, a.id LIMIT 100", [...$bindings, ...$aboutBindings, $trace]);
        $count = DB::scalar("SELECT count(*) FROM audit_log a WHERE {$known} AND a.correlation_id = ?::uuid", [...$bindings, $trace]);

        return ['entries' => $this->withoutTechnical($this->presenter->present($rows, $reader), $reader), 'hidden' => max(0, (is_numeric($count) ? (int) $count : 0) - count($rows))];
    }

    /**
     * Who last changed each setting and when (Doc 16: the provenance line). The value of a
     * security setting is not in it.
     *
     * @param  list<string>  $keys
     * @return array<string, array{by: string|null, actor_type: string, at: string}>
     */
    public function settings(Reader $reader, array $keys): array
    {
        $this->assertSees($reader, 'tenant_setting', null);
        if ($keys === []) {
            return [];
        }
        /** @var list<object{key: string, actor_label: string|null, actor_type: string, at: string}> $rows */
        $rows = DB::select("
            SELECT DISTINCT ON (a.payload->>'key') a.payload->>'key' AS key, coalesce(a.actor_label, a.on_behalf_of_label) AS actor_label, a.actor_type, to_char(a.occurred_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') AS at
            FROM audit_log a WHERE a.tenant_id = ?::uuid AND a.action_key = 'tenant.setting_changed' AND a.payload->>'key' IN (".implode(',', array_fill(0, count($keys), '?')).")
            ORDER BY a.payload->>'key', a.occurred_at DESC", [$this->context->tenantId(), ...$keys]);
        $lines = [];
        foreach ($rows as $row) {
            $lines[$row->key] = ['by' => $row->actor_label, 'actor_type' => $row->actor_type, 'at' => $row->at];
        }

        return $lines;
    }

    /**
     * @param  list<Row>  $rows
     * @return list<Entry|array{elided: true, at: string}>
     */
    private function elide(array $rows, Reader $reader): array
    {
        $entries = [];
        foreach ($this->presenter->present($rows, $reader) as $entry) {
            // Its day and no more: the exact second would tell who was at work.
            $entries[] = $entry['high'] && ! $reader->all ? ['elided' => true, 'at' => substr($entry['at'], 0, 10)] : $this->withoutTechnical([$entry], $reader)[0];
        }

        return $entries;
    }

    /**
     * IP, browser and trace belong to the full trail.
     *
     * @param  list<Entry>  $entries
     * @return list<Entry>
     */
    private function withoutTechnical(array $entries, Reader $reader): array
    {
        return $reader->all ? $entries : array_map(static fn (array $e): array => ['ip' => null, 'user_agent' => null, 'trace' => null] + $e, $entries);
    }

    /**
     * The entries that belong to an object's history.
     *
     * @return array{0: string, 1: list<mixed>}
     */
    private function about(string $type, string $id): array
    {
        $json = json_encode([['type' => $type, 'id' => $id]], JSON_THROW_ON_ERROR);
        if ($type === 'user' || $type === 'role') {
            // A person is named in every ticket they were given; their own history is about their access.
            $keys = array_merge(AuditMatrix::byModule()['rbac'] ?? [], AuditMatrix::byModule()['auth'] ?? [], ['org.team.member_added', 'org.team.member_removed', 'org.department.access_granted', 'org.department.access_revoked']);

            return ['((a.entity = ? AND a.entity_id = ?::uuid) OR (a.secondary_objects @> ?::jsonb AND a.action_key IN ('.implode(',', array_fill(0, count($keys), '?')).')))', [$type, $id, $json, ...$keys]];
        }
        if ($type === 'kb_article') {
            return ["((a.entity = 'kb_article' AND a.entity_id = ?::uuid) OR a.secondary_objects @> ?::jsonb OR (a.entity = 'kb_article_variant' AND a.entity_id IN (SELECT v.id FROM kb_article_variants v WHERE v.article_id = ?::uuid)))", [$id, $json, $id]];
        }

        return ['((a.entity = ? AND a.entity_id = ?::uuid) OR a.secondary_objects @> ?::jsonb)', [$type, $id, $json]];
    }

    /** Whoever cannot open the object gets the same "not found" as for one that does not exist (C-10). */
    private function assertSees(Reader $reader, string $type, ?string $id): void
    {
        $permission = self::DOORS[$type] ?? null;
        $sees = $permission !== null && $this->maps->mapFor($reader->user)->allows($permission) && match ($type) {
            'customer' => $this->customers->visible($reader->user, (string) $id),
            'ticket' => $this->tickets->visible($reader->user, (string) $id),
            'role' => DB::table('roles')->where('id', $id)->exists(),
            'user' => DB::table('users')->where('id', $id)->exists(),
            'kb_article' => DB::table('kb_articles')->where('id', $id)->exists(),
            default => true,
        };
        if (! $sees) {
            throw new ModelNotFoundException;
        }
    }
}
