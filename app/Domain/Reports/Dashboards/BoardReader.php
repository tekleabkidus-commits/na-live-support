<?php

declare(strict_types=1);

namespace App\Domain\Reports\Dashboards;

use App\Domain\Reports\Support\Cast;
use App\Models\User;
use App\Support\Rbac\Scopes\MembershipSource;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/** Which dashboards a person has: their own, those shared with one of their teams, and those shared with the company (FR-13). */
final class BoardReader
{
    private const COLUMNS = 'SELECT d.id, d.owner_id, u.name AS owner_name, d.name, d.widgets::text AS widgets, d.sharing, d.team_ids::text AS team_ids, d.tv::text AS tv, d.version, d.updated_at
         FROM report_dashboards d LEFT JOIN users u ON u.id = d.owner_id AND u.tenant_id = d.tenant_id
        WHERE d.tenant_id = ? AND d.deleted_at IS NULL';

    private const MINE_OR_SHARED = " AND (d.owner_id = ? OR d.sharing = 'tenant' OR (d.sharing = 'team' AND d.team_ids && ?::uuid[]))";

    public function __construct(private readonly TenantContext $context, private readonly MembershipSource $membership) {}

    /** Null for one that does not exist, was deleted, belongs to another company or is not shared with them: nobody learns which. */
    public function find(string $id, User $user): ?Board
    {
        if (preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/', $id) !== 1) {
            return null;
        }
        /** @var list<object{id: string, owner_id: string, owner_name: ?string, name: string, widgets: string, sharing: string, team_ids: string, tv: string, version: int|string, updated_at: string}> $rows */
        $rows = DB::select(self::COLUMNS.' AND d.id = ?'.self::MINE_OR_SHARED, [$this->context->tenantId(), $id, $user->identifier(), $this->teams($user)]);

        return isset($rows[0]) ? Board::fromRow($rows[0]) : null;
    }

    /** @return list<Board> own ones first, then by name */
    public function all(User $user): array
    {
        /** @var list<object{id: string, owner_id: string, owner_name: ?string, name: string, widgets: string, sharing: string, team_ids: string, tv: string, version: int|string, updated_at: string}> $rows */
        $rows = DB::select(self::COLUMNS.self::MINE_OR_SHARED.' ORDER BY (d.owner_id = ?) DESC, lower(d.name), d.id LIMIT 300', [$this->context->tenantId(), $user->identifier(), $this->teams($user), $user->identifier()]);

        return array_map(Board::fromRow(...), $rows);
    }

    /** @return list<array{id: string, name: string, people: int}> the teams a dashboard can be shared with */
    public function shareableTeams(): array
    {
        $tenant = $this->context->tenantId();
        $out = [];
        /** @var object{id: string, name: string, people: int|string} $row */
        foreach (DB::select('SELECT t.id, t.name, (SELECT count(*) FROM team_members m JOIN users u ON u.id = m.user_id AND u.disabled_at IS NULL WHERE m.team_id = t.id AND m.tenant_id = t.tenant_id) AS people
              FROM teams t WHERE t.tenant_id = ? AND t.deleted_at IS NULL ORDER BY t.name, t.id', [$tenant]) as $row) {
            $out[] = ['id' => $row->id, 'name' => $row->name, 'people' => (int) $row->people];
        }

        return $out;
    }

    private function teams(User $user): string
    {
        return Cast::toPgArray($this->membership->teamIdsFor($user));
    }
}
