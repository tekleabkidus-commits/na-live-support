<?php

declare(strict_types=1);

namespace App\Domain\Reports\Sources;

use App\Domain\Reports\Support\Cast;
use App\Domain\Tickets\Metrics\MetricExclusion;
use App\Domain\Tickets\Transitions\TicketStatus;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * The life of one ticket, rebuilt from its events (Doc 01 FR-08), so that each fact carries the department, queue,
 * holder and priority of ITS moment (EC-04). The ticket row gives today's values; the events' old values lead back.
 */
final class TicketTimeline
{
    /** @var list<array{us: int, name: string, payload: array<string, mixed>}> */
    public array $events = [];

    /** @var list<array{us: int, status: string, priority: ?string, department: ?string, queue: ?string, assignee: ?string}> one state per change, oldest first */
    public array $states = [];

    /** A responsible-gaming case: it lay in that queue at some time. Then all of it is one, from its first message on (Doc 08 BR-03). */
    public bool $rg = false;

    /** @param object{id: string, conversation_id: string, customer_id: string, status: string, priority: string, source: string, department_id: ?string, assignee_id: ?string, queue_id: ?string, merged_into: ?string, tags: string, created_us: int|string, first_reply_us: int|string|null, resolved_us: int|string|null, channel: ?string, language: ?string, origin_ticket_id: ?string} $row */
    private function __construct(public readonly object $row, public readonly bool $excluded, private readonly EventTime $time) {}

    public static function load(string $ticketId, EventTime $time): ?self
    {
        $included = app(MetricExclusion::class)->includedSql('t.status', 't.conversation_id');
        /** @var (object{id: string, conversation_id: string, customer_id: string, status: string, priority: string, source: string, department_id: ?string, assignee_id: ?string, queue_id: ?string, merged_into: ?string, tags: string, created_us: int|string, first_reply_us: int|string|null, resolved_us: int|string|null, channel: ?string, language: ?string, origin_ticket_id: ?string, counts: bool})|null $row */
        $row = DB::selectOne('SELECT t.id, t.conversation_id, t.customer_id, t.status, t.priority, t.source, t.department_id, t.assignee_id, t.queue_id, t.merged_into, t.tags, t.origin_ticket_id, '
            .EventTime::us('t.created_at').' AS created_us, '.EventTime::us('t.agent_first_response_at').' AS first_reply_us, '.EventTime::us('t.resolved_at').' AS resolved_us,
              c.channel, cu.language, '.$included.' AS counts
              FROM tickets t LEFT JOIN conversations c ON c.id = t.conversation_id LEFT JOIN customers cu ON cu.id = t.customer_id
             WHERE t.id = ?', [$ticketId]);
        if ($row === null) {
            return null;
        }
        $timeline = new self($row, ! $row->counts, $time);
        $timeline->read();
        $timeline->rg = $time->rgTicket($ticketId) || $time->rgQueue($row->queue_id) || array_filter($timeline->states, static fn (array $state): bool => $time->rgQueue($state['queue'])) !== [];

        return $timeline;
    }

    private function read(): void
    {
        // Nothing happened to a ticket before it was there. Said aloud, because row security keeps PostgreSQL from using an index on
        // what a payload holds (`->>` is not leakproof): without the time every ticket would cost thirteen months of events (NFR-03).
        /** @var list<object{name: string, payload: string, us: int|string}> $rows */
        $rows = DB::select('SELECT name, payload, '.EventTime::us('occurred_at')." AS us FROM events
             WHERE tenant_id = ? AND occurred_at >= 'epoch'::timestamptz + ? * interval '1 microsecond' - interval '1 hour' AND coalesce(payload->>'ticket_id', payload->>'source_ticket_id') = ? ORDER BY occurred_at, id",
            [app(TenantContext::class)->tenantId(), (int) $this->row->created_us, $this->row->id]);
        foreach ($rows as $row) {
            $this->events[] = ['us' => (int) $row->us, 'name' => $row->name, 'payload' => Cast::map($row->payload)];
        }

        // Today's values, led back through the "old" side of the first change of each kind.
        $state = [
            'us' => (int) $this->row->created_us,
            'status' => $this->first(['ticket.status_changed'], 'old_status', $this->row->status) ?? TicketStatus::New->value,
            'priority' => $this->first(['ticket.priority_changed'], 'old_priority', $this->row->priority),
            'department' => $this->first(['ticket.transferred', 'ticket.waiting'], 'old_department_id', $this->row->department_id),
            'queue' => null,
            'assignee' => $this->first(['ticket.assigned'], 'old_assignee_id', $this->row->assignee_id),
        ];
        if (! $this->has('ticket.waiting')) {
            $state['queue'] = $this->row->queue_id;
        }
        $this->states[] = $state;
        foreach ($this->events as $event) {
            $next = $state;
            $payload = $event['payload'];
            match ($event['name']) {
                'ticket.status_changed' => $next['status'] = Cast::str($payload['new_status'] ?? null) ?? $next['status'],
                'ticket.priority_changed' => $next['priority'] = Cast::str($payload['new_priority'] ?? null),
                'ticket.transferred' => $next['department'] = Cast::str($payload['new_department_id'] ?? null),
                'ticket.waiting' => $next = [
                    ...$next, 'queue' => Cast::str($payload['queue'] ?? null) ?? $next['queue'],
                    // A place in a queue can take the ticket to another department, without a transfer. Older events do not say.
                    'department' => array_key_exists('new_department_id', $payload) ? Cast::str($payload['new_department_id']) : $next['department'],
                ],
                'ticket.assigned' => $next['assignee'] = Cast::str($payload['new_assignee_id'] ?? null),
                default => null,
            };
            if ($next !== $state) {
                $next['us'] = max($event['us'], $state['us']); // outbox times are whole seconds: never before the ticket itself
                $this->states[] = $next;
                $state = $next;
            }
        }
    }

    /** @return array{us: int, status: string, priority: ?string, department: ?string, queue: ?string, assignee: ?string} */
    public function at(int $us): array
    {
        $found = $this->states[0];
        foreach ($this->states as $state) {
            if ($state['us'] <= $us) {
                $found = $state;
            }
        }

        return $found;
    }

    /** @return list<array{us: int, name: string, payload: array<string, mixed>}> */
    public function named(string ...$names): array
    {
        return array_values(array_filter($this->events, static fn (array $event): bool => in_array($event['name'], $names, true)));
    }

    public function has(string $name): bool
    {
        return $this->named($name) !== [];
    }

    /**
     * The dimensions every fact of this ticket carries at one instant.
     *
     * @param  array{us: int, status: string, priority: ?string, department: ?string, queue: ?string, assignee: ?string}|null  $state
     * @return array{departmentId: ?string, queueId: ?string, teamIds: list<string>, agentId: ?string, channel: ?string, language: ?string, priority: ?string, tags: list<string>, rg: bool, ticketId: string, conversationId: string, refType: string, refId: string}
     */
    public function dims(int $us, ?string $agentId = null, ?array $state = null): array
    {
        $state ??= $this->at($us);
        $agent = $agentId ?? $state['assignee'];

        return [
            'departmentId' => $state['department'] ?? $this->time->departmentOfQueue($state['queue']),
            'queueId' => $state['queue'],
            'teamIds' => $this->time->teamsOf($agent, $us),
            'agentId' => $agent,
            'channel' => $this->row->channel,
            'language' => $this->row->language,
            'priority' => $state['priority'],
            'tags' => Cast::pgArray($this->row->tags),
            'rg' => $this->rg,
            'ticketId' => $this->row->id,
            'conversationId' => $this->row->conversation_id,
            'refType' => 'ticket',
            'refId' => $this->row->id,
        ];
    }

    /** @param list<string> $events */
    private function first(array $events, string $key, ?string $today): ?string
    {
        foreach ($this->events as $row) {
            if (in_array($row['name'], $events, true) && array_key_exists($key, $row['payload'])) {
                return Cast::str($row['payload'][$key]);
            }
        }

        return $today;
    }
}
