<?php

declare(strict_types=1);

namespace App\Domain\Reports\Schedules;

use App\Domain\Reports\Exports\ExportPanels;
use App\Domain\Reports\Exports\ExportRefused;
use App\Domain\Reports\Exports\ExportRights;
use App\Domain\Reports\Query\FormulaCard;
use App\Domain\Reports\Query\ReportViewer;
use App\Domain\Reports\Registry\MetricRegistry;
use App\Domain\Reports\Support\Cast;
use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Tenancy\TenantContext;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * FR-17, EC-06: a standing order stops rather than guesses. It checks before each run that the owner is there and may still
 * see everything that was frozen for them, that the dashboard exists, and that every number is still in use.
 */
final class ScheduleGuard
{
    public const OWNER_OFF = 'owner_off';

    public const OWNER_RIGHTS = 'owner_rights';

    public const OWNER_SCOPE = 'owner_scope';

    public const DASHBOARD = 'dashboard_gone';

    public const RETIRED = 'metric_retired';

    public const OUTDATED = 'needs_update';

    public const BY_HAND = 'by_hand';

    public function __construct(
        private readonly ExportRights $rights,
        private readonly ExportPanels $panels,
        private readonly MetricRegistry $registry,
        private readonly FormulaCard $formula,
        private readonly ReportBell $bell,
        private readonly AuditLogger $audit,
        private readonly TenantContext $context,
    ) {}

    /** @return array{reason: string, detail: array<string, string>}|null null = it may run */
    public function trouble(ScheduleRow $schedule): ?array
    {
        $owner = User::query()->find($schedule->ownerId);
        $name = $owner instanceof User ? (Cast::str($owner->getAttribute('name')) ?? '') : '';
        if (! $owner instanceof User || $owner->isDisabled()) {
            $since = $owner?->getAttribute('disabled_at');

            return ['reason' => self::OWNER_OFF, 'detail' => ['name' => $name, 'since' => $since instanceof DateTimeInterface ? $since->format(DATE_ATOM) : '']];
        }
        if (! $this->rights->maySchedule($owner) || ! $this->rights->mayExport($owner) || ! $this->rights->mayView($owner)) {
            return ['reason' => self::OWNER_RIGHTS, 'detail' => ['name' => $name]];
        }
        if (! ExportRights::covers(ReportViewer::of($owner), $schedule->viewer)) {
            return ['reason' => self::OWNER_SCOPE, 'detail' => ['name' => $name]];
        }
        try {
            $faults = $this->panels->faults($schedule->target(), $owner, $schedule->swaps());
        } catch (ExportRefused) {
            return ['reason' => self::DASHBOARD, 'detail' => []];
        }
        foreach ($faults as $fault) {
            if ($fault['metric'] !== null && $fault['instead'] !== null) {
                return ['reason' => self::RETIRED, 'detail' => ['metric' => $fault['metric'], 'label' => $this->label($fault['metric']), 'instead' => $fault['instead'], 'instead_label' => $this->label($fault['instead']), 'panel' => $fault['panel']]];
            }
        }

        return $faults === [] ? null : ['reason' => self::OUTDATED, 'detail' => ['panel' => $faults[0]['panel'], 'code' => $faults[0]['code']]];
    }

    /** @param array<string, string> $detail */
    public function pause(ScheduleRow $schedule, string $reason, array $detail, ?User $by = null): bool
    {
        return DB::transaction(function () use ($schedule, $reason, $detail, $by): bool {
            $done = DB::update("UPDATE report_schedules SET state = 'paused', paused_reason = ?, paused_detail = ?::jsonb, updated_at = clock_timestamp() WHERE tenant_id = ? AND id = ? AND state = 'active' AND deleted_at IS NULL",
                [$reason, json_encode((object) $detail, JSON_THROW_ON_ERROR), $this->context->tenantId(), $schedule->id]) === 1;
            if (! $done) {
                return false;
            }
            $this->audit->record('report.schedule.paused', 'report_schedule', $schedule->id, $by === null ? AuditActor::System : AuditActor::Staff, ['name' => $schedule->name, 'reason' => $reason, 'detail' => $detail, 'owner_id' => $schedule->ownerId], actorId: $by?->identifier());
            if ($by === null) {
                $this->bell->ring(ReportBell::STOPPED, (string) Str::uuid7(), $this->bell->keepersOf($schedule->ownerId), ['schedule_id' => $schedule->id, 'kind' => 'paused']);
            }

            return true;
        });
    }

    private function label(string $key): string
    {
        $metric = $this->registry->find($key);

        return $metric === null ? $key : $this->formula->fullLabel($metric);
    }
}
