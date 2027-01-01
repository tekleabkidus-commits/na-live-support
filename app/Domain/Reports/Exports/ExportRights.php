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
        $both = $frozen->and($now);
        if ($both->reachesNothing()) {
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

    /**
     * Whether a file shows its reader nothing that they may not see today. Names count only where the file has some.
     */
    public function stillFits(User $user, ExportRow $export): bool
    {
        $now = ReportViewer::of($user);
        if (! self::covers($now->atMost(people: false, rg: true), $export->writtenWith->unnamed())) {
            return false;
        }

        return $now->seesPeople || ! $export->writtenWith->seesPeople || ! $this->panels->namesPeople(ExportTarget::read($export->target), $user);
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

    /** Whether somebody may still see everything that was frozen for them: a standing order stops where this is false (FR-17). */
    public static function covers(ReportViewer $now, ReportViewer $frozen): bool
    {
        return $frozen->and($now)->toArray() === $frozen->toArray();
    }
}
