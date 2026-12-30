<?php

declare(strict_types=1);

namespace App\Domain\Sla\Instances;

use App\Domain\Tickets\Escalation\EscalateTicket;
use App\Domain\Tickets\Escalation\EscalationPath;
use App\Domain\Tickets\Transitions\IllegalTransition;
use App\Domain\Tickets\Transitions\TicketStatus;
use App\Domain\Tickets\Transitions\TransitionRefused;
use App\Models\Ticket;
use App\Support\Settings\SettingsRepository;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Doc 12 FR-08: "on breach, escalate automatically", per Doc 06 FR-23 with the reason written in the policy.
 *
 * The page offers no target, so the path is supervisor review: the other two paths of FR-23 name one. Policies saved
 * earlier carry the path "ticket.escalate" without a target and mean the same (the rule action reads it so, too).
 *
 * Doc 06 FR-04 allows "escalated" from "open" only. On any other status nothing is changed and the log says why. The
 * door changes the status and nothing else: queue, department and holder stay (CLAUDE.md N-11).
 */
final class BreachEscalation
{
    public const PATHS = [EscalationPath::SUPERVISOR_REVIEW, 'ticket.escalate'];

    /** Doc 06 FR-23. */
    public const MIN_REASON = 10;

    public function __construct(
        private readonly EscalateTicket $escalate,
        private readonly SettingsRepository $settings,
    ) {}

    /** What a policy may save. A missing hook is fine; a hook names no row, so nothing else is saved with it. */
    public static function assertValid(mixed $escalation): void
    {
        if ($escalation === null) {
            return;
        }
        if (! is_array($escalation) || array_diff(array_keys($escalation), ['path', 'reason']) !== []
            || ! in_array($escalation['path'] ?? null, self::PATHS, true) || ! is_string($escalation['reason'] ?? null)) {
            throw new InvalidArgumentException('a breach escalation is a path and a reason (FR-08)');
        }
        if (mb_strlen(trim($escalation['reason'])) < self::MIN_REASON) {
            throw new InvalidArgumentException(sprintf('the escalation reason needs at least %d characters (Doc 06 FR-23)', self::MIN_REASON));
        }
    }

    public function onBreach(string $instanceId, string $stage, mixed $escalation): void
    {
        if (! is_array($escalation)) {
            return;
        }
        $ticket = Ticket::query()->find(DB::table('sla_instances')->where('id', $instanceId)->value('ticket_id'));
        if (! $ticket instanceof Ticket) {
            return;
        }
        if ($ticket->status() !== TicketStatus::Open) {
            $this->notEscalated($ticket, $stage, 'status_'.$ticket->status()->value);

            return;
        }
        $reason = is_string($escalation['reason'] ?? null) ? $escalation['reason'] : '';
        $language = $this->settings->get('tenant.default_language');
        $label = __('workflow.ui.sla.'.$stage, [], is_string($language) ? $language : 'en');
        try {
            // A step of its own inside the breach: when it is refused, the breach stays.
            DB::transaction(fn (): Ticket => $this->escalate->escalateBySystem(
                $ticket, EscalationPath::supervisorReview(), strtr($reason, ['{stage}' => is_string($label) ? $label : $stage]), 'sla:'.$instanceId,
            ));
        } catch (IllegalTransition) {
            $this->notEscalated($ticket, $stage, IllegalTransition::CODE);
        } catch (TransitionRefused $e) {
            $this->notEscalated($ticket, $stage, $e->refusalCode);
        } catch (DomainException) {
            $this->notEscalated($ticket, $stage, 'refused');
        }
    }

    private function notEscalated(Ticket $ticket, string $stage, string $why): void
    {
        Log::warning('sla.breach_not_escalated', ['ticket_id' => $ticket->identifier(), 'stage' => $stage, 'reason' => $why]);
    }
}
