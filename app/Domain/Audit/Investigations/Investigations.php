<?php

declare(strict_types=1);

namespace App\Domain\Audit\Investigations;

use App\Domain\Audit\Reading\EntryFilters;
use App\Domain\Audit\Reading\EntryQuery;
use App\Domain\Audit\Reading\Reader;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Saved sets of filters (Doc 17 FR-09): personal, or shared with everybody who holds audit.view.
 * What is saved is the question, never its answer, so somebody who lost audit.view keeps a list
 * that opens nothing (EC-08), and two readers of a shared one each see what they may see.
 *
 * @phpstan-import-type Filters from EntryFilters
 *
 * @phpstan-type Investigation array{id: string, name: string, filters: Filters, shared: bool, mine: bool, owner: string|null, created_at: string, last_viewed_at: string|null, new_entries: int|null}
 */
final class Investigations
{
    public function __construct(private readonly TenantContext $context, private readonly AuditLogger $audit, private readonly EntryQuery $entries) {}

    /** @return list<Investigation> the newest 100; the count of new entries is only for whoever may read them */
    public function list(Reader $reader): array
    {
        /** @var list<object{id: string, name: string, filters: string, shared: bool, owner_id: string, owner: string|null, created_at: string, last_viewed_at: string|null}> $rows */
        $rows = DB::select("
            SELECT i.id, i.name, i.filters, i.shared, i.owner_id, u.name AS owner, to_char(i.created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS created_at,
                   to_char(v.last_viewed_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') AS last_viewed_at
            FROM audit_investigations i JOIN users u ON u.id = i.owner_id
            LEFT JOIN audit_investigation_views v ON v.investigation_id = i.id AND v.user_id = ?
            WHERE i.deleted_at IS NULL AND (i.owner_id = ? OR (i.shared AND ?)) ORDER BY i.created_at DESC, i.id LIMIT 100", [$reader->user->identifier(), $reader->user->identifier(), $reader->all]);

        // A shared question about responsible gaming is not there for somebody who may not know of it.
        $rows = array_values(array_filter($rows, static fn (object $row): bool => $row->owner_id === $reader->user->identifier() || $reader->mayKnow((array) json_decode($row->filters, true))));

        return array_map(function (object $row) use ($reader): array {
            /** @var Filters $filters */
            $filters = json_decode($row->filters, true);

            return [
                'id' => $row->id, 'name' => $row->name, 'filters' => $filters, 'shared' => $row->shared, 'mine' => $row->owner_id === $reader->user->identifier(), 'owner' => $row->owner,
                'created_at' => $row->created_at, 'last_viewed_at' => $row->last_viewed_at,
                'new_entries' => $reader->all && $row->last_viewed_at !== null ? $this->entries->count($reader, $filters, $row->last_viewed_at) : null,
            ];
        }, $rows);
    }

    /** @param array<string, mixed> $filters */
    public function save(Reader $reader, string $name, array $filters, bool $shared): string
    {
        $id = (string) Str::uuid7();
        $clean = EntryFilters::from($filters);
        DB::transaction(function () use ($id, $reader, $name, $clean, $shared): void {
            DB::table('audit_investigations')->insert(['id' => $id, 'tenant_id' => $this->context->tenantId(), 'owner_id' => $reader->user->identifier(), 'name' => $name, 'filters' => json_encode((object) $clean, JSON_THROW_ON_ERROR), 'shared' => $shared]);
            $this->audit->record('audit.investigation.saved', 'audit_investigation', $id, AuditActor::Staff, ['name' => $name, 'shared' => $shared, 'filters' => $clean], actorId: $reader->user->identifier());
        });
        $this->seen($reader, $id);

        return $id;
    }

    /** Only the owner renames, shares or deletes. */
    public function change(Reader $reader, string $id, ?string $name, ?bool $shared): void
    {
        DB::transaction(function () use ($reader, $id, $name, $shared): void {
            $row = $this->mine($reader, $id);
            if ($name !== null && $name !== $row->name) {
                DB::table('audit_investigations')->where('id', $id)->update(['name' => $name, 'updated_at' => DB::raw('now()')]);
                $this->audit->record('audit.investigation.saved', 'audit_investigation', $id, AuditActor::Staff, ['name' => $name, 'old' => ['name' => $row->name], 'new' => ['name' => $name]], actorId: $reader->user->identifier());
            }
            if ($shared !== null && $shared !== $row->shared) {
                DB::table('audit_investigations')->where('id', $id)->update(['shared' => $shared, 'updated_at' => DB::raw('now()')]);
                $this->audit->record('audit.investigation.shared', 'audit_investigation', $id, AuditActor::Staff, ['shared' => $shared, 'old' => ['shared' => $row->shared], 'new' => ['shared' => $shared]], actorId: $reader->user->identifier());
            }
        });
    }

    public function delete(Reader $reader, string $id): void
    {
        DB::transaction(function () use ($reader, $id): void {
            $row = $this->mine($reader, $id);
            DB::table('audit_investigations')->where('id', $id)->update(['deleted_at' => DB::raw('now()')]);
            $this->audit->record('audit.investigation.deleted', 'audit_investigation', $id, AuditActor::Staff, ['name' => $row->name], actorId: $reader->user->identifier());
        });
    }

    /**
     * Open one: its filters, and from now on "new" counts from here.
     *
     * @return array{id: string, name: string, filters: Filters}
     */
    public function open(Reader $reader, string $id): array
    {
        /** @var object{id: string, name: string, filters: string, owner_id: string}|null $row */
        $row = Str::isUuid($id) ? DB::table('audit_investigations')->where('id', $id)->whereNull('deleted_at')
            ->where(static fn (Builder $q) => $q->where('owner_id', $reader->user->identifier())->orWhere('shared', true))->first(['id', 'name', 'filters', 'owner_id']) : null;
        if ($row === null || ($row->owner_id !== $reader->user->identifier() && ! $reader->mayKnow((array) json_decode($row->filters, true)))) {
            throw new ModelNotFoundException;
        }
        $this->seen($reader, $id);
        /** @var Filters $filters */
        $filters = json_decode($row->filters, true);

        return ['id' => $row->id, 'name' => $row->name, 'filters' => $filters];
    }

    private function seen(Reader $reader, string $id): void
    {
        DB::insert('INSERT INTO audit_investigation_views (tenant_id, investigation_id, user_id, last_viewed_at) VALUES (?, ?, ?, clock_timestamp())
            ON CONFLICT (tenant_id, investigation_id, user_id) DO UPDATE SET last_viewed_at = excluded.last_viewed_at', [$this->context->tenantId(), $id, $reader->user->identifier()]);
    }

    /** @return object{name: string, shared: bool} */
    private function mine(Reader $reader, string $id): object
    {
        /** @var object{name: string, shared: bool}|null $row */
        $row = Str::isUuid($id) ? DB::table('audit_investigations')->where('id', $id)->where('owner_id', $reader->user->identifier())->whereNull('deleted_at')->lockForUpdate()->first(['name', 'shared']) : null;

        return $row ?? throw new ModelNotFoundException;
    }
}
