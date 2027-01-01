<?php

declare(strict_types=1);

namespace App\Domain\Tickets\Placement;

use App\Models\User;
use App\Support\Rbac\CapabilityMapProvider;
use Illuminate\Support\Facades\DB;

/**
 * May this viewer be told in which queue and department a ticket lies?
 *
 * Doc 08 BR-03 keeps the gambling-help flag to the people who hold customers.rg_flag.view. A ticket
 * takes its queue's department with it (PlaceInQueue), so naming that one place would say what the
 * flag says. Every door that shows a ticket's queue or department asks here first; who may OPEN the
 * ticket is not decided here (Doc 03 FR-03, TicketScope).
 */
final class PlaceVisibility
{
    public function __construct(private readonly CapabilityMapProvider $verdicts) {}

    public function mayNameQueue(User $viewer, string $queueId): bool
    {
        return ! DB::table('queues')->where('id', $queueId)->where('is_rg', true)->exists() || $this->seesFlags($viewer);
    }

    /** The department that holds the gambling-help queue, whether or not it holds others (as SentimentDetails has it). */
    public function mayNameDepartment(User $viewer, string $departmentId): bool
    {
        return ! DB::table('queues')->where('department_id', $departmentId)->where('is_rg', true)->exists() || $this->seesFlags($viewer);
    }

    private function seesFlags(User $viewer): bool
    {
        return $this->verdicts->verdictFor($viewer, 'customers.rg_flag.view')->allowed;
    }
}
