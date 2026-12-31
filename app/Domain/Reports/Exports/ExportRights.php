<?php

declare(strict_types=1);

namespace App\Domain\Reports\Exports;

use App\Domain\Reports\Query\ReportViewer;
use App\Models\User;
use App\Support\Rbac\CapabilityMapProvider;

/**
 * SEC-01, EC-10: a file is computed for the viewer that was frozen when it was asked for, and never for more than that
 * person may still see when it is written. The race that remains is the time between picking up the job and this check.
 */
final class ExportRights
{
    private const ORDER = ['None' => 0, 'Own' => 1, 'Team' => 2, 'Dept' => 3, 'All' => 4];

    public function __construct(private readonly CapabilityMapProvider $maps, private readonly ExportPanels $panels) {}

    /** @throws ExportRefused */
    public function atRun(?User $user, ReportViewer $frozen, ExportTarget $target): ReportViewer
    {
        if ($user === null || $user->isDisabled()) {
            throw new ExportRefused(ExportRefused::GONE);
        }
        if (! $this->mayExport($user)) {
            throw new ExportRefused(ExportRefused::NO_EXPORT);
        }
        $now = ReportViewer::of($user);
        $both = self::intersect($frozen, $now);
        if ($both->scope === 'None') {
            throw new ExportRefused(ExportRefused::NO_VIEW);
        }
        if (! self::opens($target, $both)) {
            throw new ExportRefused(ExportRefused::TARGET);
        }
        if ($frozen->seesPeople && ! $now->seesPeople && $this->panels->namesPeople($target, $user)) {
            throw new ExportRefused(ExportRefused::PEOPLE);
        }

        return $both;
    }

    /** The platform's own report is a page for the scope All only; its file is too. */
    public static function opens(ExportTarget $target, ReportViewer $viewer): bool
    {
        return $viewer->scope !== 'None' && ($target->kind !== 'report' || $target->key !== 'platform' || $viewer->seesAll());
    }

    public function mayExport(User $user): bool
    {
        return $this->maps->verdictFor($user, 'reports.export')->allowed;
    }

    public function mayView(User $user): bool
    {
        return $this->maps->verdictFor($user, 'reports.view')->allowed;
    }

    public function maySchedule(User $user): bool
    {
        return $this->maps->verdictFor($user, 'reports.schedule')->allowed;
    }

    /** The narrower of the two in every respect. */
    public static function intersect(ReportViewer $a, ReportViewer $b): ReportViewer
    {
        [$low, $high] = self::ORDER[$a->scope] <= self::ORDER[$b->scope] ? [$a, $b] : [$b, $a];
        $bounded = in_array($low->scope, ['Team', 'Dept'], true);
        $departments = $bounded && $high->scope !== 'All' ? array_values(array_intersect($low->departmentIds, $high->departmentIds)) : $low->departmentIds;
        $teams = $low->scope === 'Team' && $high->scope === 'Team' ? array_values(array_intersect($low->teamIds, $high->teamIds)) : $low->teamIds;
        $nothing = ($low->scope === 'Dept' && $departments === []) || ($low->scope === 'Team' && $teams === []) || $a->userId !== $b->userId;

        return new ReportViewer($a->userId, $nothing ? 'None' : $low->scope, $departments, $teams, $a->seesPeople && $b->seesPeople, $a->seesRg && $b->seesRg);
    }

    /** Whether somebody may still see everything that was frozen for them: a standing order stops where this is false (FR-17). */
    public static function covers(ReportViewer $now, ReportViewer $frozen): bool
    {
        return self::intersect($frozen, $now)->toArray() === $frozen->toArray();
    }
}
