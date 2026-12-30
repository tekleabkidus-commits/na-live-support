<?php

declare(strict_types=1);

namespace App\Domain\Routing\Rescue;

use App\Domain\Inbox\ReadModels\SystemViews;
use App\Domain\Inbox\Status\AgentStatus;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Events\EventPublisher;
use App\Support\Settings\SettingsRepository;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Doc 11 FR-16 a/c / AC-06 — the `rescue_flags` writer (SCHEMA AMENDMENT 5 ADDITION 1).
 * ONE live flag per ticket (partial unique — a second `flag()` is a no-op that returns the
 * live id); flags are CLEARED, never deleted; `rescue.flagged{reason}` feeds Doc 07's
 * projector (P-C2) and Doc 16; `routing.rescue.flagged` audited as system.
 */
final class RescueFlags
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly EventPublisher $events,
        private readonly AuditLogger $audit,
        private readonly RescueTimers $timers,
        private readonly SettingsRepository $settings,
        private readonly AgentStatus $status,
    ) {}

    public function live(string $ticketId): ?string
    {
        $id = DB::table('rescue_flags')->where('ticket_id', $ticketId)->whereNull('cleared_at')->value('id');

        return is_string($id) ? $id : null;
    }

    /** Flag (idempotent on a live flag). Returns the live flag id. */
    public function flag(string $ticketId, string $reason): string
    {
        $live = $this->live($ticketId);
        if ($live !== null) {
            return $live;
        }
        $conversationId = DB::table('tickets')->where('id', $ticketId)->value('conversation_id');
        $id = (string) Str::uuid7();
        DB::transaction(function () use ($id, $ticketId, $reason, $conversationId): void {
            DB::table('rescue_flags')->insert(['id' => $id, 'tenant_id' => $this->context->tenantId(), 'ticket_id' => $ticketId, 'reason' => $reason]);
            $this->events->publish('rescue.flagged', ['tenant_id' => $this->context->tenantId(), 'ticket_id' => $ticketId, 'conversation_id' => is_string($conversationId) ? $conversationId : null, 'reason' => $reason]);
            $this->audit->record('routing.rescue.flagged', 'ticket', $ticketId, AuditActor::System, ['ticket_id' => $ticketId, 'reason' => $reason]);
        });

        return $id;
    }

    /**
     * Schema Amendment 5, addition 1: a flag ends when the ticket is placed or a supervisor acts. The list
     * projector asks with each ticket event, before it reads the ticket again.
     *
     * Only a flag that is OLDER than the event ends: an event can arrive late. Both ids are UUIDv7 (C-11);
     * `events.occurred_at` has whole seconds only.
     *
     * @param  array<string, mixed>  $payload
     */
    public function settle(string $eventId, string $event, array $payload): void
    {
        $ended = match ($event) {
            // Somebody has it now, or it is back in the queue: then only "orphaned" still waits for a place.
            'ticket.assigned' => is_string($payload['new_assignee_id'] ?? null) ? ['heartbeat_lost', 'orphaned'] : ['heartbeat_lost'],
            'ticket.assignee_deactivated' => ['heartbeat_lost'],
            'ticket.transferred' => ($payload['actor_type'] ?? null) === 'staff' ? ['orphaned'] : [], // a rule is no supervisor, and names no place
            'ticket.status_changed' => in_array($payload['new_status'] ?? null, SystemViews::OPEN_FAMILY, true) ? [] : ['heartbeat_lost', 'orphaned'],
            default => [],
        };
        if ($ended !== [] && is_string($payload['ticket_id'] ?? null)) {
            DB::table('rescue_flags')->where('ticket_id', $payload['ticket_id'])->whereNull('cleared_at')
                ->whereIn('reason', $ended)->where('id', '<', $eventId)
                ->update(['cleared_at' => DB::raw('clock_timestamp()')]);
        }

        // Somebody has the ticket now, or has it again after an undo. When that agent is lost too, their timer may
        // have run already: it must ask once more, or nobody hears of this ticket.
        $given = match ($event) {
            'ticket.assigned', 'ticket.spam_unmarked' => $payload['ticket_id'] ?? null,
            'ticket.unmerged' => $payload['source_ticket_id'] ?? null,
            // Out of spam by "Open" or by the reopen door; or this event ends the ticket, came late, and that is undone already.
            'ticket.status_changed' => $ended !== [] || ($payload['old_status'] ?? null) === 'spam' ? $payload['ticket_id'] ?? null : null,
            default => null,
        };
        if (is_string($given)) {
            $this->askAgainWhenLost($given);
        }
    }

    private function askAgainWhenLost(string $ticketId): void
    {
        $holder = DB::table('tickets as t')->join('agent_statuses as a', 'a.user_id', '=', 't.assignee_id')
            ->where('t.id', $ticketId)->whereIn('t.status', SystemViews::OPEN_FAMILY)
            ->where('a.status', 'away')->where('a.reason', 'heartbeat_lost')->value('a.user_id');
        $tenantId = $this->context->tenantId();
        if (! is_string($holder) || $this->live($ticketId) !== null || $this->timers->score($tenantId, HeartbeatRescue::KIND, $holder) !== null) {
            return;
        }
        $this->timers->arm($tenantId, HeartbeatRescue::KIND, $holder, $this->timers->now() + $this->minutes() * 60);
    }

    public function minutes(): int
    {
        $m = $this->settings->get('routing.rescue.minutes');

        return is_numeric($m) ? max(1, (int) $m) : 10;
    }

    /**
     * The same amendment: the flags of a lost agent end when that agent is back.
     *
     * Ticket by ticket, under the row the sweep holds while it writes a flag: without the wait this would read past
     * a flag that is not committed yet. When the agent is not back by now, only a flag that is OLDER than the event
     * ends, as in settle().
     *
     * @return list<string> the tickets whose place in the lists has to be read again; also those of an earlier try
     */
    public function agentIsBack(string $userId, string $eventId): array
    {
        $held = DB::table('tickets')->where('assignee_id', $userId)->whereIn('status', SystemViews::OPEN_FAMILY)->orderBy('id')->pluck('id')->all();
        foreach ($held as $ticketId) {
            DB::transaction(function () use ($ticketId, $userId, $eventId): void {
                $stillTheirs = DB::table('tickets')->where('id', $ticketId)->where('assignee_id', $userId)->lock('FOR NO KEY UPDATE')->exists();
                if ($stillTheirs) {
                    DB::table('rescue_flags')->where('ticket_id', $ticketId)->where('reason', 'heartbeat_lost')->whereNull('cleared_at')
                        ->unless($this->status->isBack($userId), static fn ($newer) => $newer->where('id', '<', $eventId))->update(['cleared_at' => DB::raw('clock_timestamp()')]);
                }
            });
        }

        // The queue tries again within minutes when a list could not be written; by then the flag has ended already.
        /** @var list<string> $tickets */
        $tickets = DB::table('rescue_flags')->whereIn('ticket_id', $held)->where('reason', 'heartbeat_lost')
            ->where('cleared_at', '>', DB::raw("clock_timestamp() - interval '15 minutes'"))->distinct()->pluck('ticket_id')->all();

        return $tickets;
    }

    /** Clear the live flag (no-op when none). */
    public function clear(string $ticketId, bool $autoReturned = false): void
    {
        DB::table('rescue_flags')->where('ticket_id', $ticketId)->whereNull('cleared_at')
            ->update(['cleared_at' => DB::raw('clock_timestamp()'), 'auto_returned' => $autoReturned]);
    }
}
