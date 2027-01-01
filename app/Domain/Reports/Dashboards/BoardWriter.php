<?php

declare(strict_types=1);

namespace App\Domain\Reports\Dashboards;

use App\Domain\Reports\Query\ReportAsk;
use App\Domain\Reports\Support\Cast;
use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Every change of a dashboard (FR-13, T-07, H-29). Only its owner changes one; whoever sees a shared one can make a copy.
 * The version a screen has read goes with every save: when somebody (or the same person in another window) was quicker, the
 * save is refused and nothing is overwritten.
 */
final class BoardWriter
{
    public function __construct(private readonly TenantContext $context, private readonly BoardLayout $layout, private readonly AuditLogger $audit) {}

    /**
     * @param  list<BoardWidget>  $widgets
     * @param  array<string, mixed>  $ask
     */
    public function create(User $owner, string $name, array $widgets, array $ask, ?Board $copied = null): string
    {
        $name = $this->name($name);
        $this->layout->check($widgets, $copied->widgets ?? []);
        $id = (string) Str::uuid7();
        $tv = ['ask' => $this->ask($ask)] + ($copied?->tv->toArray() ?? []);
        DB::transaction(function () use ($id, $owner, $name, $widgets, $tv, $copied): void {
            DB::insert('INSERT INTO report_dashboards (id, tenant_id, owner_id, name, widgets, tv) VALUES (?, ?, ?, ?, ?::jsonb, ?::jsonb)',
                [$id, $this->context->tenantId(), $owner->identifier(), $name, $this->json($widgets), json_encode($tv, JSON_THROW_ON_ERROR)]);
            $this->record('report.dashboard.created', $id, $owner, ['name' => $name, 'widgets' => count($widgets), 'copied_from' => $copied?->id]);
        });

        return $id;
    }

    /**
     * @param  list<BoardWidget>  $widgets
     * @param  array<string, mixed>  $ask
     * @return int the new version
     */
    public function save(Board $board, User $owner, int $version, string $name, array $widgets, array $ask): int
    {
        $name = $this->name($name);
        $this->layout->check($widgets, $board->widgets);
        $kept = $this->ask($ask);

        return $this->change($board, $version, 'name = ?, widgets = ?::jsonb, tv = jsonb_set(tv, \'{ask}\', ?::jsonb)', [$name, $this->json($widgets), json_encode($kept, JSON_THROW_ON_ERROR)],
            fn () => $this->record('report.dashboard.updated', $board->id, $owner, ['name' => $name, 'widgets' => count($widgets), 'before' => ['name' => $board->name, 'widgets' => count($board->widgets)], 'part' => 'widgets']));
    }

    /** @param array<string, mixed> $config */
    public function configureTv(Board $board, User $owner, int $version, array $config): int
    {
        $tv = TvConfig::from($config);
        $ids = array_map(static fn (BoardWidget $widget): string => $widget->id, $board->widgets);
        foreach ($tv->pages as $page) {
            if ($page['widgets'] === [] || array_diff($page['widgets'], $ids) !== []) {
                throw new BoardRefused('tv', (string) __('reports_builder.refused.tv_page'));
            }
        }

        return $this->change($board, $version, "tv = ?::jsonb || jsonb_build_object('ask', coalesce(tv->'ask', '{}'::jsonb))", [json_encode($tv->toArray(), JSON_THROW_ON_ERROR)],
            fn () => $this->record('report.dashboard.updated', $board->id, $owner, ['name' => $board->name, 'widgets' => count($board->widgets), 'part' => 'tv', 'tv' => ['before' => $board->tv->toArray(), 'after' => $tv->toArray()]]));
    }

    /** @param list<string> $teamIds */
    public function share(Board $board, User $owner, int $version, string $sharing, array $teamIds): int
    {
        if (! in_array($sharing, Board::SHARING, true)) {
            throw new BoardRefused('teams', (string) __('reports_builder.refused.sharing'));
        }
        $teamIds = $sharing === 'team' ? array_values(array_unique($teamIds)) : [];
        if ($sharing === 'team') {
            $known = array_filter($teamIds, static fn (string $id): bool => Str::isUuid($id));
            $live = $known === [] ? 0 : DB::table('teams')->where('tenant_id', $this->context->tenantId())->whereNull('deleted_at')->whereIn('id', $known)->count();
            if ($teamIds === [] || $live !== count($teamIds)) {
                throw new BoardRefused('teams', (string) __('reports_builder.refused.teams'));
            }
        }

        return $this->change($board, $version, 'sharing = ?, team_ids = ?::uuid[]', [$sharing, Cast::toPgArray($teamIds)],
            fn () => $this->record('report.dashboard.shared', $board->id, $owner, ['from' => $board->sharing, 'to' => $sharing, 'from_teams' => $board->teamIds, 'team_ids' => $teamIds]));
    }

    /** Kept in the store and gone from every list; its wall screens end with it. */
    public function delete(Board $board, User $owner): void
    {
        DB::transaction(function () use ($board, $owner): void {
            $gone = DB::update('UPDATE report_dashboards SET deleted_at = clock_timestamp(), updated_at = clock_timestamp() WHERE tenant_id = ? AND id = ? AND deleted_at IS NULL', [$this->context->tenantId(), $board->id]);
            if ($gone === 0) {
                throw new BoardRefused('conflict', (string) __('reports_builder.refused.deleted'));
            }
            $walls = DB::update('UPDATE report_tv_screens SET revoked_at = clock_timestamp() WHERE tenant_id = ? AND dashboard_id = ? AND revoked_at IS NULL', [$this->context->tenantId(), $board->id]);
            $this->record('report.dashboard.deleted', $board->id, $owner, ['name' => $board->name, 'sharing' => $board->sharing, 'screens' => $walls]);
        });
    }

    /**
     * @param  list<string>  $bindings
     * @param  callable(): void  $audit
     */
    private function change(Board $board, int $version, string $set, array $bindings, callable $audit): int
    {
        return DB::transaction(function () use ($board, $version, $set, $bindings, $audit): int {
            /** @var list<object{version: int|string}> $rows */
            $rows = DB::select("UPDATE report_dashboards SET {$set}, version = version + 1, updated_at = clock_timestamp() WHERE tenant_id = ? AND id = ? AND version = ? AND deleted_at IS NULL RETURNING version",
                [...$bindings, $this->context->tenantId(), $board->id, $version]);
            if ($rows === []) {
                throw new BoardRefused('conflict', (string) __('reports_builder.refused.conflict'), version: $board->version);
            }
            $audit();

            return (int) $rows[0]->version;
        });
    }

    private function name(string $name): string
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        if ($name === '' || mb_strlen($name) > 120) {
            throw new BoardRefused('name', (string) __('reports_builder.refused.name'));
        }

        return $name;
    }

    /**
     * @param  array<string, mixed>  $ask
     * @return array<string, mixed>
     */
    private function ask(array $ask): array
    {
        try {
            $kept = ReportAsk::from(array_intersect_key($ask, array_flip(['preset', 'from', 'to', 'compare'])))->toKeep();
            unset($kept['filters']);

            return $kept;
        } catch (InvalidArgumentException $e) {
            throw new BoardRefused('range', $e->getMessage());
        }
    }

    /** @param list<BoardWidget> $widgets */
    private function json(array $widgets): string
    {
        return json_encode(array_map(static function (BoardWidget $widget): array {
            try {
                $spec = $widget->panel()->toArray(); // only what the registry's shape knows is kept
            } catch (InvalidArgumentException) {
                $spec = $widget->spec;
            }

            return ['spec' => $spec] + $widget->toArray();
        }, $widgets), JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $payload */
    private function record(string $action, string $id, User $actor, array $payload): void
    {
        $this->audit->record(actionKey: $action, entity: 'report_dashboard', entityId: $id, actorType: AuditActor::Staff, payload: $payload, actorId: $actor->identifier());
    }
}
