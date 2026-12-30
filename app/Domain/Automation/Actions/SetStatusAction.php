<?php

declare(strict_types=1);

namespace App\Domain\Automation\Actions;

use App\Domain\Tickets\Guards\Move;
use App\Domain\Tickets\Guards\MoveGuard;
use App\Domain\Tickets\Guards\TicketNotActionable;
use App\Domain\Tickets\Transitions\IllegalTransition;
use App\Domain\Tickets\Transitions\TicketStatus;
use App\Domain\Tickets\Transitions\TicketTransitionService;
use App\Domain\Tickets\Transitions\TransitionContext;
use Illuminate\Support\Facades\DB;

/**
 * Doc 12 FR-03/BR-02/AC-01 — set_status THROUGH Doc 06's transition service,
 * actor system (FR-04's own vocabulary; TransitionContext refuses a User on a
 * system act — misattribution is structurally impossible). An ILLEGAL
 * transition FAILS THIS ACTION with the service's own reason and the chain
 * continues — §21's "no bypass powers" line, executed.
 */
final class SetStatusAction implements AutomationAction
{
    use ArmSupport;

    public function __construct(private readonly TicketTransitionService $transitions, private readonly MoveGuard $guard) {}

    public function run(array $action, string $executionId, int $automationDepth, array $basis = []): array
    {
        $ticket = $this->ticketOf($executionId);
        $to = is_string($action['status'] ?? null) ? TicketStatus::tryFrom($action['status']) : null;
        if ($ticket === null || $to === null) {
            return ['action' => 'set_status', 'outcome' => 'failed', 'reason' => $ticket === null ? 'no_ticket' : 'unknown_status'];
        }
        $superseded = $this->superseded($basis, 'ticket.status', $ticket->getAttribute('status'));
        // N-11 / Doc 11 BR-02: marking as spam asks the move guard, as the staff door does. It is asked before
        // anything is written and answers last, so a step the status does not allow reads the same for every ticket.
        $refusal = null;
        if ($to === TicketStatus::Spam) {
            try {
                $this->guard->permit($ticket, Move::Spam);
            } catch (TicketNotActionable $refused) {
                $refusal = $refused;
            }
        }
        try {
            DB::transaction(function () use ($ticket, $to, $refusal): void {
                $step = $this->transitions->transition($ticket, $to, TransitionContext::system('automation rule'));
                if ($refusal !== null && $step->changed) {
                    throw $refusal;
                }
            });
        } catch (IllegalTransition $e) {
            return ['action' => 'set_status', 'outcome' => 'failed', 'reason' => IllegalTransition::CODE, 'detail' => $e->getMessage(), 'superseded_state' => $superseded];
        } catch (TicketNotActionable) {
            return ['action' => 'set_status', 'outcome' => 'failed', 'reason' => 'operation_refused', 'superseded_state' => $superseded];
        }

        $outcome = ['action' => 'set_status', 'outcome' => 'ok'];
        if ($superseded) {
            $outcome['superseded_state'] = true;
        }

        return $outcome;
    }
}
