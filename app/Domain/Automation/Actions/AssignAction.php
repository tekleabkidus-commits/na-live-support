<?php

declare(strict_types=1);

namespace App\Domain\Automation\Actions;

use App\Domain\Routing\Pipeline\RoutingPipeline;
use App\Models\Ticket;
use Illuminate\Support\Facades\DB;

/**
 * Doc 12 FR-03/BR-02/§7 — assign VIA DOC 11, literally: the arm hands the
 * ticket to RoutingPipeline::route with trigger=automation (FR-17's own
 * vocabulary — the decision record shows the automation trigger distinctly)
 * and the EXPLICIT QUEUE as FR-08 step 2's first rung. Placement, ranking,
 * strategy assignment, capacity, RG finality and the record all belong to the
 * engine — this arm re-implements NONE of it (EC-01's superseded honesty rides
 * the queue fact). A DIRECTED-AGENT assignment rides P-DOORS clause 3's
 * pipeline hint (countersigned, option a): tried FIRST, never instead — the
 * engine stays the one assigner and every guard (capacity, eligibility, RG
 * finality) applies unchanged.
 */
final class AssignAction implements AutomationAction
{
    use ArmSupport;

    public function __construct(private readonly RoutingPipeline $pipeline) {}

    public function run(array $action, string $executionId, int $automationDepth, array $basis = []): array
    {
        $ticket = $this->ticketOf($executionId);
        if (! $ticket instanceof Ticket) {
            return ['action' => 'assign', 'outcome' => 'failed', 'reason' => 'no_ticket'];
        }
        $directed = is_string($action['assignee_id'] ?? null) ? $action['assignee_id'] : null;
        $queueId = is_string($action['queue_id'] ?? null) ? $action['queue_id'] : null;
        if ($queueId === null && $directed === null) {
            return ['action' => 'assign', 'outcome' => 'failed', 'reason' => 'no_target'];
        }
        if ($ticket->getAttribute('assignee_id') !== null) {
            // BR-03's spirit: a human (or an earlier rule) already won; assignment
            // is not re-litigated by a later action (EC-01 honesty, not force).
            return ['action' => 'assign', 'outcome' => 'failed', 'reason' => 'already_assigned', 'superseded_state' => true];
        }
        if ($queueId !== null && ! DB::table('queues as q')->join('departments as d', 'd.id', '=', 'q.department_id')->where('q.id', $queueId)
            ->whereNull('q.deleted_at')->where('q.is_active', true)->whereNull('d.deleted_at')->where('d.is_active', true)->exists()) {
            return ['action' => 'assign', 'outcome' => 'failed', 'reason' => 'queue_not_used']; // gone since the rule was saved: the ticket stays where it is
        }
        $superseded = $this->superseded($basis, 'ticket.queue_id', $ticket->getAttribute('queue_id'));
        // P-DOORS clause 3 (countersigned, option a): the directed assignee is a
        // PIPELINE HINT — tried first, every guard applies, RG finality upstream.
        // A named queue brings its own department (Doc 11 FR-03). A rule that names only a person moves the
        // ticket nowhere: it is offered where it waits now.
        $result = $this->pipeline->route($ticket, 'automation', array_filter([
            'explicit_department_id' => $queueId === null ? $ticket->department_id : null,
            'explicit_queue_id' => $queueId ?? $ticket->getAttribute('queue_id'),
            'explicit_assignee_id' => $directed,
        ], is_string(...)));

        // The log says what became of the rule's own words, not only that the engine ran (EC-01 honesty).
        $failure = match (true) {
            $result['outcome'] === 'parked_error' => 'routing_parked',
            // The help queue is final (BR-02) and is not told here: everybody who reads rules reads this log (N-11).
            $queueId !== null && $result['queue_id'] !== strtolower($queueId) && ! DB::table('queues')->where('id', $result['queue_id'])->where('is_rg', true)->exists() => 'queue_not_used',
            default => null,
        };
        $outcome = ['action' => 'assign', 'outcome' => $failure === null ? 'ok' : 'failed', 'routing_outcome' => $result['outcome']];
        if ($failure !== null) {
            $outcome['reason'] = $failure;
        } elseif ($directed !== null && $result['assigned_to'] !== strtolower($directed)) {
            $outcome['reason'] = 'person_not_available'; // done as far as a rule can: a hint, never force (clause 3)
        }
        if ($superseded) {
            $outcome['superseded_state'] = true;
        }

        return $outcome;
    }
}
