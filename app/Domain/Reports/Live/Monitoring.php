<?php

declare(strict_types=1);

namespace App\Domain\Reports\Live;

use App\Domain\Tickets\Storage\TicketScope;
use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Rbac\CapabilityMapProvider;
use Illuminate\Support\Facades\DB;

/**
 * FR-11 (B5-C08): a supervisor looks over an agent's shoulder. The conversation opens in the ordinary thread; what this
 * adds is the banner around it, and the entry in the audit log: no banner without the entry, so nobody watches unseen by
 * the log.
 *
 * A whisper is an internal note written there through the note door of Doc 04. That door has no way to a customer
 * (BR-01, N-04), so there is nothing here that could send one.
 */
final class Monitoring
{
    public function __construct(private readonly CapabilityMapProvider $maps, private readonly TicketScope $tickets, private readonly AuditLogger $audit) {}

    /** @return array{agent: string, customer: ?string, whisper: bool, t: array<mixed>}|null null: nothing to watch here, or no right to */
    public function open(User $supervisor, string $ticketId): ?array
    {
        $map = $this->maps->mapFor($supervisor);
        if (! $map->allows('supervision.monitor') || ! $this->tickets->visible($supervisor, $ticketId)) {
            return null;
        }
        /** @var object{assignee_id: string, agent: string, customer: ?string}|null $ticket */
        $ticket = DB::table('tickets as t')->join('users as u', 'u.id', '=', 't.assignee_id')->leftJoin('customers as c', 'c.id', '=', 't.customer_id')->where('t.id', $ticketId)
            ->first(['t.assignee_id', 'u.name as agent', DB::raw('coalesce(c.display_name, c.username) as customer')]);
        if ($ticket === null || $ticket->assignee_id === $supervisor->identifier()) {
            return null; // nobody works on it, or it is one's own ticket
        }
        $this->audit->record('supervision.monitor_opened', 'ticket', $ticketId, AuditActor::Staff, ['ticket_id' => $ticketId, 'agent_id' => $ticket->assignee_id], actorId: $supervisor->identifier());

        return ['agent' => $ticket->agent, 'customer' => $ticket->customer, 'whisper' => $map->allows('supervision.whisper') && $map->allows('tickets.note'), 't' => (array) __('reports_live.monitor')];
    }
}
