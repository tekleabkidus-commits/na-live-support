<?php

declare(strict_types=1);

namespace App\Domain\Reports\Dashboards;

use App\Domain\Reports\Query\ReportViewer;
use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Rbac\CapabilityMapProvider;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * FR-12, SEC-04: the walls. One is opened by a person for a dashboard they see, or for the live floor. The link is given
 * once; the database keeps its hash. What a wall shows hangs on its maker every time it loads: when that person is disabled,
 * loses the right or no longer sees the dashboard, the wall goes dark by itself.
 */
final class TvScreens
{
    /** Days a link lives; a wall that hangs longer gets a new one. */
    public const LIFE = [1, 7, 30, 90];

    private const PER_PERSON = 20;

    public function __construct(
        private readonly TenantContext $context,
        private readonly BoardReader $boards,
        private readonly CapabilityMapProvider $maps,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array{id: string, token: string, expires_at: string} the token is given here and never again */
    public function open(User $maker, ?Board $board, string $label, int $days): array
    {
        $label = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $label)), 0, 80);
        if ($label === '' || ! in_array($days, self::LIFE, true)) {
            throw new BoardRefused('tv', (string) __('reports_builder.refused.tv_form'));
        }
        if (! $this->mayShow(ReportViewer::of($maker))) {
            throw new BoardRefused('tv', (string) __('reports_builder.refused.tv_own'));
        }
        $tenant = $this->context->tenantId();
        $token = TvToken::mint($tenant);
        $id = (string) Str::uuid7();
        $expires = DB::transaction(function () use ($maker, $board, $label, $days, $tenant, $token, $id): string {
            if (DB::table('report_tv_screens')->where('tenant_id', $tenant)->where('created_by', $maker->identifier())->whereNull('revoked_at')->whereRaw('expires_at > clock_timestamp()')->count() >= self::PER_PERSON) {
                throw new BoardRefused('screens', (string) __('reports_builder.refused.tv_many', ['max' => self::PER_PERSON]));
            }
            /** @var object{expires_at: string} $row */
            $row = DB::selectOne("INSERT INTO report_tv_screens (id, tenant_id, dashboard_id, created_by, label, token_hash, expires_at) VALUES (?, ?, ?, ?, ?, ?, clock_timestamp() + ? * interval '1 day') RETURNING expires_at",
                [$id, $tenant, $board?->id, $maker->identifier(), $label, TvToken::hash($token), $days]);
            $this->record('report.tv.opened', $id, $maker, ['label' => $label, 'dashboard_id' => $board?->id, 'expires_at' => $row->expires_at]);

            return $row->expires_at;
        });

        return ['id' => $id, 'token' => $token, 'expires_at' => (new \DateTimeImmutable($expires))->format(DATE_ATOM)];
    }

    /**
     * The walls a person has opened, and those that show one of their dashboards.
     *
     * @return list<array{id: string, label: string, dashboard_id: ?string, by: string, mine: bool, expires_at: string, last_seen_at: ?string, on_air: bool}>
     */
    public function of(User $user, ?string $dashboardId = null): array
    {
        /** @var list<object{id: string, label: string, dashboard_id: ?string, by_name: ?string, created_by: string, expires_at: string, last_seen_at: ?string, on_air: bool}> $rows */
        $rows = DB::select("SELECT s.id, s.label, s.dashboard_id, u.name AS by_name, s.created_by, s.expires_at, s.last_seen_at, coalesce(s.last_seen_at > clock_timestamp() - interval '10 minutes', false) AS on_air
              FROM report_tv_screens s LEFT JOIN users u ON u.id = s.created_by AND u.tenant_id = s.tenant_id
              LEFT JOIN report_dashboards d ON d.id = s.dashboard_id AND d.tenant_id = s.tenant_id
             WHERE s.tenant_id = ? AND s.revoked_at IS NULL AND s.expires_at > clock_timestamp() AND (s.created_by = ? OR d.owner_id = ?) AND (?::uuid IS NULL OR s.dashboard_id = ?::uuid)
             ORDER BY s.created_at DESC, s.id LIMIT 200", [$this->context->tenantId(), $user->identifier(), $user->identifier(), $dashboardId, $dashboardId]);
        $time = static fn (?string $at): ?string => $at === null ? null : (new \DateTimeImmutable($at))->format(DATE_ATOM);

        return array_map(static fn (object $row): array => ['id' => $row->id, 'label' => $row->label, 'dashboard_id' => $row->dashboard_id, 'by' => $row->by_name ?? '', 'mine' => $row->created_by === $user->identifier(),
            'expires_at' => (string) $time($row->expires_at), 'last_seen_at' => $time($row->last_seen_at), 'on_air' => $row->on_air], $rows);
    }

    /** True when a wall was ended; false when this person has no such wall. */
    public function revoke(User $user, string $id): bool
    {
        if (! Str::isUuid($id)) {
            return false;
        }

        return DB::transaction(function () use ($user, $id): bool {
            /** @var list<object{label: string, dashboard_id: ?string}> $rows */
            $rows = DB::select('UPDATE report_tv_screens s SET revoked_at = clock_timestamp() WHERE s.tenant_id = ? AND s.id = ? AND s.revoked_at IS NULL
                  AND (s.created_by = ? OR EXISTS (SELECT 1 FROM report_dashboards d WHERE d.id = s.dashboard_id AND d.tenant_id = s.tenant_id AND d.owner_id = ?)) RETURNING s.label, s.dashboard_id',
                [$this->context->tenantId(), $id, $user->identifier(), $user->identifier()]);
            if ($rows === []) {
                return false;
            }
            $this->record('report.tv.revoked', $id, $user, ['label' => $rows[0]->label, 'dashboard_id' => $rows[0]->dashboard_id]);

            return true;
        });
    }

    /**
     * What stands behind a token, with its company already bound. Null = there is no such screen (unknown, ended or run
     * out: nobody is told which). 'off' = the screen is right, but its maker may not show this any more.
     */
    public function show(string $token): TvScreen|string|null
    {
        /** @var object{id: string, label: string, dashboard_id: ?string, created_by: string}|null $row */
        $row = DB::selectOne('SELECT id, label, dashboard_id, created_by FROM report_tv_screens WHERE tenant_id = ? AND token_hash = ? AND revoked_at IS NULL AND expires_at > clock_timestamp()', [$this->context->tenantId(), TvToken::hash($token)]);
        if ($row === null) {
            return null;
        }
        DB::update("UPDATE report_tv_screens SET last_seen_at = clock_timestamp() WHERE tenant_id = ? AND id = ? AND (last_seen_at IS NULL OR last_seen_at < clock_timestamp() - interval '1 minute')", [$this->context->tenantId(), $row->id]);
        $maker = User::query()->find($row->created_by);
        if ($maker === null || $maker->isDisabled() || ! $this->maps->verdictFor($maker, 'reports.view')->allowed) {
            return 'off';
        }
        if ($row->dashboard_id === null && ! $this->maps->verdictFor($maker, 'reports.supervisor.live')->allowed) {
            return 'off';
        }
        $viewer = ReportViewer::of($maker);
        $board = $row->dashboard_id === null ? null : $this->boards->find($row->dashboard_id, $maker);
        if (! $this->mayShow($viewer) || ($row->dashboard_id !== null && $board === null)) {
            return 'off';
        }

        return new TvScreen($row->id, $row->label, $board, $viewer->withoutPeople(), is_string($maker->locale) && $maker->locale !== '' ? $maker->locale : '');
    }

    /** With the scope Own every number is one person's own: that is no thing for a corridor (US-05). */
    private function mayShow(ReportViewer $viewer): bool
    {
        return in_array($viewer->scope, ['Team', 'Dept', 'All'], true);
    }

    /** @param array<string, mixed> $payload */
    private function record(string $action, string $id, User $actor, array $payload): void
    {
        $this->audit->record(actionKey: $action, entity: 'report_tv_screen', entityId: $id, actorType: AuditActor::Staff, payload: $payload, actorId: $actor->identifier());
    }
}
