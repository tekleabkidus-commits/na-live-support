<?php

declare(strict_types=1);

namespace App\Domain\Reports\Schedules;

use App\Domain\Notifications\NotificationGate;
use App\Domain\Reports\Exports\ExportRights;
use App\Models\User;

/**
 * Tells somebody about a file or a schedule, through the one gate (Doc 16 T-05): what the person, their role and the
 * company decided holds for the bell and for the email. What is stored are ids only; the names are looked up when it is read.
 */
final class ReportBell
{
    public const READY = 'notify.reports.export_ready';

    public const FAILED = 'notify.reports.export_failed';

    public const DELIVERED = 'notify.reports.delivered';

    public const STOPPED = 'notify.reports.schedule_stopped';

    public function __construct(private readonly NotificationGate $gate, private readonly ExportRights $rights) {}

    /**
     * @param  string  $about  the id of the thing that happened: ringing twice for the same one rings once
     * @param  list<string>  $userIds
     * @param  array<string, string>  $ids
     */
    public function ring(string $category, string $about, array $userIds, array $ids): void
    {
        foreach (array_unique($userIds) as $userId) {
            $this->gate->tell($category, $userId, $about, $ids);
        }
    }

    /**
     * Whom a trouble with a schedule concerns: its owner, or, once the owner is gone, everybody who can repair it.
     *
     * @return list<string>
     */
    public function keepersOf(string $ownerId): array
    {
        $owner = User::query()->find($ownerId);
        if ($owner instanceof User && ! $owner->isDisabled() && $this->rights->maySchedule($owner)) {
            return [$ownerId];
        }
        $out = [];
        foreach (User::query()->whereNull('disabled_at')->get() as $user) {
            if (! $user->isServiceAccount() && $this->rights->maySchedule($user)) {
                $out[] = $user->identifier();
            }
        }

        return $owner instanceof User && ! $owner->isDisabled() ? [$ownerId, ...$out] : $out;
    }
}
