<?php

declare(strict_types=1);

namespace App\Domain\Routing\Rescue;

use App\Domain\Inbox\ReadModels\ListProjector;
use App\Domain\Inbox\Status\AgentStatus;
use App\Models\Ticket;
use App\Support\Settings\SettingsRepository;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Doc 11 FR-16a — "heartbeat-lost agent (Doc 07 FR-28) with active assigned open tickets →
 * after routing.rescue.minutes (default 10) tickets flagged in the Rescue view and — if
 * routing.rescue.auto — returned to queue with a system note".
 *
 * ARMED on `agent.status_changed{reason: heartbeat_lost}` (one timer per agent, deadline =
 * DB now + minutes), DISARMED when the agent is no longer lost (Online, or Away by choice: Doc 07 FR-28,
 * "Away keeps assignments"); the sweep's visit RE-CHECKS under DB time: the agent still lost (AgentStatus::current materializes
 * a dead heartbeat; a supervisor's Away or Offline does not end the loss) and each ticket still assigned to them and open-family — then FLAGS
 * (`RescueFlags`, one live flag per ticket) and, with `routing.rescue.auto`, RETURNS through
 * the `SystemReturn` port (P-C6, landed 9b: Doc 06's unassignBySystem behind SystemReturnViaDoc06).
 * The flag ends when the agent is back (here), or when a supervisor acts (RescueFlags::settle, asked by the list projector).
 */
final class HeartbeatRescue
{
    public const KIND = 'heartbeat';

    public function __construct(
        private readonly TenantContext $context,
        private readonly SettingsRepository $settings,
        private readonly RescueTimers $timers,
        private readonly RescueFlags $flags,
        private readonly AgentStatus $status,
        private readonly SystemReturn $return,
        private readonly ListProjector $lists,
    ) {}

    public function minutes(): int
    {
        return $this->flags->minutes();
    }

    public function autoReturn(): bool
    {
        return (bool) $this->settings->get('routing.rescue.auto');
    }

    /**
     * agent.status_changed: arm on heartbeat loss (only when they hold open tickets), disarm when they are no longer lost.
     * The event can be old, or come twice: whether the agent is lost NOW, and since when, says the row.
     *
     * @return bool false: the event is old and something newer decides, nothing was done
     */
    public function onStatusChanged(string $eventId, string $userId, string $status, ?string $reason): bool
    {
        if ($reason !== 'heartbeat_lost') {
            if ($this->status->lostSince($userId) !== null) {
                // A supervisor set a status: the loss goes on counting. Any other event is old: the agent is lost again.
                return $reason === 'forced' && $status !== 'online';
            }
            // "Away" or "Offline" set by a supervisor brings nobody back.
            foreach ($status === 'online' || $reason !== 'forced' ? $this->flags->agentIsBack($userId, $eventId) : [] as $ticketId) {
                $this->lists->recomputeTicket($ticketId);
            }
            $this->disarm($userId); // last: it looks once more, so an agent lost again meanwhile keeps the timer

            return true;
        }
        $since = $this->status->lostSince($userId);
        if ($since === null) {
            return false;
        }
        if ($this->openTickets($userId) !== []) {
            $this->timers->arm($this->context->tenantId(), self::KIND, $userId, $since + $this->minutes() * 60);
        }

        return true;
    }

    /**
     * The sweep's visit.
     *
     * @return array{flagged: int, returned: int, outcome: string}
     */
    public function visit(string $userId): array
    {
        $this->status->current($userId); // a browser that went silent is written down first
        if (! $this->status->isLost($userId)) {
            $this->disarm($userId);

            return ['flagged' => 0, 'returned' => 0, 'outcome' => 'released'];
        }
        $tickets = $this->openTickets($userId);
        if ($tickets === []) {
            $this->disarm($userId);

            return ['flagged' => 0, 'returned' => 0, 'outcome' => 'nothing_held'];
        }
        $flagged = 0;
        $returned = 0;
        foreach ($tickets as $listed) {
            $this->whileStillHeld($listed, $userId, function (Ticket $ticket) use (&$flagged): void {
                if ($this->flags->live($ticket->identifier()) === null) {
                    $this->flags->flag($ticket->identifier(), 'heartbeat_lost');
                    $flagged++;
                }
            });
            if (! $this->autoReturn()) {
                continue;
            }
            $this->whileStillHeld($listed, $userId, function (Ticket $ticket) use (&$returned): void {
                $this->return->returnToQueue($ticket, 'rescue:heartbeat_lost');
                $this->flags->clear($ticket->identifier(), autoReturned: true);
                $returned++;
            });
        }
        $this->disarm($userId);   // flagged (and returned when auto): the timer's job is done

        return ['flagged' => $flagged, 'returned' => $returned, 'outcome' => match (true) {
            $returned > 0 => 'returned',
            $flagged > 0 || $this->status->isLost($userId) => 'flagged',
            default => 'released', // they came back before the first step
        }];
    }

    /**
     * The timer has done its job. A ticket that this agent got meanwhile armed nothing, because the timer was still
     * there: so look once more AFTER it is gone. What comes later than this look arms the timer itself.
     */
    private function disarm(string $userId): void
    {
        $this->timers->disarm($this->context->tenantId(), self::KIND, $userId);
        foreach ($this->status->isLost($userId) ? $this->openTickets($userId) : [] as $ticket) {
            if ($this->flags->live($ticket->identifier()) === null) {
                $this->timers->arm($this->context->tenantId(), self::KIND, $userId, $this->timers->now() + $this->minutes() * 60);

                return;
            }
        }
    }

    /**
     * The list may be old: another sweep, or a supervisor, was there since. So each step asks for the row
     * again, holds it until the step is written, and leaves a ticket alone that this agent holds no more,
     * or when the agent is back by now; then its flag goes too. NO KEY: a row that only names the ticket (a split writes one) can
     * still be written beside it; a plain FOR UPDATE shuts it out, and the split holds the chat that the
     * return needs next.
     *
     * @param  Closure(Ticket): void  $step
     */
    private function whileStillHeld(Ticket $listed, string $userId, Closure $step): void
    {
        $isBack = DB::transaction(function () use ($listed, $userId, $step): bool {
            $ticket = $this->heldBy($userId)->whereKey($listed->identifier())->lock('FOR NO KEY UPDATE')->first();
            if (! $ticket instanceof Ticket) {
                return false;
            }
            if ($this->status->isBack($userId)) {
                $this->flags->clear($ticket->identifier()); // nobody has to rescue it any more

                return true;
            }
            if (! $this->status->isLost($userId)) {
                return false; // under a supervisor's status, and the browser is there: nothing new, and what is flagged stays
            }
            $step($ticket);

            return false;
        });
        if ($isBack) {
            $this->lists->recomputeTicket($listed->identifier());
        }
    }

    /** @return list<Ticket> */
    private function openTickets(string $userId): array
    {
        return array_values($this->heldBy($userId)->orderBy('id')->get()->all());
    }

    /** @return Builder<Ticket> */
    private function heldBy(string $userId): Builder
    {
        return Ticket::query()->where('assignee_id', $userId)
            ->whereIn('status', ['new', 'open', 'pending_customer', 'pending_internal', 'escalated']);
    }
}
