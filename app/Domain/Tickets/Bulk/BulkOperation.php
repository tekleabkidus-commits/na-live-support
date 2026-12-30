<?php

declare(strict_types=1);

namespace App\Domain\Tickets\Bulk;

use App\Domain\Tickets\Storage\TicketScope;
use App\Jobs\Tickets\TicketBulkJob;
use App\Models\User;
use App\Support\Database\OwnRow;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * FR-25's submit door: a batch of INDIVIDUALLY validated operations, queued.
 *
 * WHAT IS CHECKED HERE AND WHAT IS DELIBERATELY NOT. A known action, and 1 to 200
 * deduplicated tickets that exist FOR THIS PERSON: scope decides "the object set on which
 * action permissions operate" (Doc 03 FR-03), so a ticket outside it answers exactly like
 * one that does not exist (C-10). TicketBulkJob asks again per item. PERMISSIONS ARE NOT CHECKED
 * AT SUBMIT — SEC-04/EC-12 place the check per item, LIVE at execution, and a
 * submit-time gate would be exactly the stale snapshot EC-12 forbids (revoke between
 * submit and execution must fail the remaining items, so execution is where the
 * question is asked). The route's RequirePermission (Doc 07's mounting) still gates
 * who can reach the door at all.
 *
 * THE 200 CAP is FR-25's number and the DB CHECK enforces it below the app; the
 * mobile cap of 25 is §9's CLIENT rule (the bulk-jobs migration records the same
 * reading) — the server takes what the spec allows, the client offers less.
 */
final class BulkOperation
{
    public const MAX_ITEMS = 200;

    public const ACTIONS = ['assign', 'transfer', 'tag', 'priority', 'resolve', 'close', 'spam'];

    public function __construct(private readonly TicketScope $scope) {}

    /**
     * The destination of a group transfer is looked up before any job is written (C-10). A transfer that names none
     * is answered on each ticket, as before.
     *
     * @param  array<string, mixed>  $params
     */
    public function assertParams(string $action, array $params): void
    {
        $departmentId = $params['department_id'] ?? '';
        if ($action !== 'transfer' || (is_string($departmentId) && trim($departmentId) === '')) {
            return;
        }
        if (! OwnRow::exists('departments', $departmentId)) {
            throw new BulkParamsRefused('unknown department');
        }
    }

    /**
     * @param  list<string>  $ticketIds
     * @param  array<string, mixed>  $params
     * @return string the bulk job id — the progress drawer's subscription key
     */
    public function submit(User $actor, string $action, array $ticketIds, array $params = []): string
    {
        if (! in_array($action, self::ACTIONS, true)) {
            throw new DomainException(sprintf('unknown bulk action "%s" — FR-25 fixes seven.', $action));
        }

        $this->assertParams($action, $params);

        $ids = array_values(array_unique($ticketIds));

        if ($ids === []) {
            throw new DomainException('a bulk operation with no tickets does nothing (FR-25).');
        }

        if (count($ids) > self::MAX_ITEMS) {
            throw new DomainException(sprintf('FR-25 caps a batch at %d tickets; this one has %d. Split the selection.', self::MAX_ITEMS, count($ids)));
        }

        // A ticket outside the scope and one that does not exist are left out alike (C-10): one that
        // left while the person was choosing never blocks the others (FR-25's partial success).
        $ids = $this->scope->visibleIds($actor, $ids);
        if ($ids === []) {
            throw new DomainException('the selection contains tickets that do not exist here (FR-25).');
        }

        $jobId = (string) Str::uuid7();

        DB::transaction(function () use ($jobId, $actor, $action, $ids, $params): void {
            DB::table('ticket_bulk_jobs')->insert([
                'id' => $jobId,
                'tenant_id' => $actor->getAttribute('tenant_id'),
                'requested_by' => $actor->identifier(),
                'action' => $action,
                'params' => json_encode($params, JSON_THROW_ON_ERROR),
                'total' => count($ids),
                // `status` deliberately unnamed: the column defaults to 'queued', and
                // bulk-state writes live in BulkJobStore (the NFR-03 constraint).
            ]);

            foreach ($ids as $position => $ticketId) {
                DB::table('ticket_bulk_job_items')->insert([
                    'id' => (string) Str::uuid7(),
                    'tenant_id' => $actor->getAttribute('tenant_id'),
                    'bulk_job_id' => $jobId,
                    'ticket_id' => $ticketId,
                    'position' => $position,
                    // `status` defaults to 'pending' — same rule as the job row.
                ]);
            }
        });

        // afterCommit is the bus default (C-06): the worker can never race a batch
        // whose rows are not yet visible.
        TicketBulkJob::dispatch($jobId);

        return $jobId;
    }
}
