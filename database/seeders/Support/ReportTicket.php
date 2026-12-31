<?php

declare(strict_types=1);

namespace Database\Seeders\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** One ticket's life, told step by step; `save()` writes the row as it ended up and every event of the way there. */
final class ReportTicket
{
    public readonly string $id;

    public readonly string $customerId;

    /** @var array<string, mixed> */
    private array $row;

    /** @var list<array{0: string, 1: string, 2: array<string, mixed>}> */
    private array $events = [];

    /** @var list<array{policy: string, name: string, row: array<string, mixed>}> */
    private array $stages = [];

    /** @param array<string, mixed> $row */
    public function __construct(private readonly ReportWorld $world, private readonly string $chat, string $created, array $row)
    {
        $this->id = (string) Str::uuid7();
        $customer = DB::connection('pgsql_platform')->table('conversations')->where('id', $chat)->value('customer_id');
        $this->customerId = is_string($customer) ? $customer : '';
        $this->row = $row + [
            'id' => $this->id, 'conversation_id' => $chat, 'customer_id' => $this->customerId, 'number' => $world->nextNumber(), 'status' => 'new', 'priority' => 'normal', 'source' => 'agent',
            'subject' => '[FIXTURE] ticket', 'created_at' => $world->at($created), 'last_status_changed_at' => $world->at($created), 'updated_at' => $world->at($created),
        ];
        $this->tell($created, 'ticket.created', ['customer_id' => $this->customerId, 'source' => $this->row['source'], 'actor_type' => 'system', 'actor_id' => null]);
    }

    public function waits(string $local, string $queueId, int $position = 1): self
    {
        $this->row['queue_id'] = $queueId;
        $this->row['queued_at'] = $this->world->at($local);

        return $this->tell($local, 'ticket.waiting', ['queue' => $queueId, 'position' => $position]);
    }

    public function assigned(string $local, ?string $userId, string $by = 'system'): self
    {
        $this->tell($local, 'ticket.assigned', ['old_assignee_id' => $this->row['assignee_id'] ?? null, 'new_assignee_id' => $userId, 'by' => $by]);
        $this->row['assignee_id'] = $userId;

        return $this;
    }

    public function transferred(string $local, string $departmentId, ?string $by = null): self
    {
        $this->tell($local, 'ticket.transferred', ['old_department_id' => $this->row['department_id'] ?? null, 'new_department_id' => $departmentId, 'assignee_retained' => false, 'actor_type' => 'staff', 'actor_id' => $by]);
        $this->row['department_id'] = $departmentId;

        return $this;
    }

    public function prioritised(string $local, string $priority): self
    {
        $this->tell($local, 'ticket.priority_changed', ['old_priority' => $this->row['priority'], 'new_priority' => $priority, 'actor_type' => 'system', 'actor_id' => null]);
        $this->row['priority'] = $priority;

        return $this;
    }

    public function status(string $local, string $status, string $actorType = 'staff', ?string $actorId = null): self
    {
        $this->tell($local, 'ticket.status_changed', ['old_status' => $this->row['status'], 'new_status' => $status, 'actor_type' => $actorType, 'actor_id' => $actorId]);
        $this->row['status'] = $status;
        $this->row['last_status_changed_at'] = $this->row['updated_at'] = $this->world->at($local);

        return $this;
    }

    /** A person's public answer; the first one is the ticket's first reply. */
    public function reply(string $local, string $userId, string $state = 'delivered'): self
    {
        $message = $this->world->message($local, $this->chat, 'agent', $userId, $state);
        $this->row['first_response_at'] ??= $this->world->at($local);
        $this->row['agent_first_response_at'] ??= $this->world->at($local);
        $this->row['first_response_message_id'] ??= $message;
        $this->row['agent_first_response_message_id'] ??= $message;

        return $this;
    }

    public function resolved(string $local, ?string $userId, string $by = 'staff'): self
    {
        $this->status($local, 'resolved', $by, $userId);
        $this->row['resolved_at'] = $this->world->at($local);

        return $this->tell($local, 'ticket.resolved', ['actor_type' => $by, 'actor_id' => $userId]);
    }

    public function reopened(string $local): self
    {
        $from = $this->row['status'];
        $this->status($local, 'open', 'customer');
        $this->row['resolved_at'] = null;
        $this->row['reopened_count'] = 1 + (is_int($this->row['reopened_count'] ?? null) ? $this->row['reopened_count'] : 0);

        return $this->tell($local, 'ticket.reopened', ['from_status' => $from, 'reopened_count' => $this->row['reopened_count'], 'assignee_id' => $this->row['assignee_id'] ?? null, 'actor_type' => 'customer', 'actor_id' => null]);
    }

    public function closed(string $local): self
    {
        $this->status($local, 'closed', 'system');
        $this->row['closed_at'] = $this->world->at($local);

        return $this->tell($local, 'ticket.closed', ['actor_type' => 'system', 'actor_id' => null]);
    }

    /** Doc 06 A-13: a ticket merged away is closed without ticket.closed. */
    public function mergedInto(string $local, self $target, ?string $by = null): self
    {
        $this->status($local, 'closed', 'staff', $by);
        $this->row['closed_at'] = $this->world->at($local);
        $this->row['merged_into'] = $target->id;
        $this->events[] = [$local, 'ticket.merged', ['source_ticket_id' => $this->id, 'target_ticket_id' => $target->id, 'source_conversation_id' => $this->chat, 'target_conversation_id' => $target->chat, 'actor_type' => 'staff', 'actor_id' => $by]];

        return $this;
    }

    public function spam(string $local): self
    {
        $this->status($local, 'spam');

        return $this->tell($local, 'ticket.spam_marked', ['conversation_blocked' => false, 'actor_type' => 'staff', 'actor_id' => null]);
    }

    public function escalated(string $local, string $path = 'team_lead'): self
    {
        $this->status($local, 'escalated');

        return $this->tell($local, 'ticket.escalated', ['path' => $path, 'target_id' => null, 'reason' => 'fixture', 'actor_type' => 'staff', 'actor_id' => null]);
    }

    /** @param array<string, mixed> $payload any other event of this ticket */
    public function tell(string $local, string $name, array $payload): self
    {
        $this->events[] = [$local, $name, ['ticket_id' => $this->id, 'conversation_id' => $this->chat] + $payload];

        return $this;
    }

    /**
     * One stage of a service level: when its clock began, how long it allowed, how it ended.
     *
     * @param  list<array{0: string, 1: string, 2: string}>  $pauses  from, until, why
     */
    public function sla(string $policyId, string $policyName, string $stage, string $start, int $seconds, ?string $met = null, ?string $breached = null, ?string $warned = null, array $pauses = []): self
    {
        $at = fn (?string $local): ?string => $local === null ? null : $this->world->at($local);
        $this->stages[] = ['policy' => $policyId, 'name' => $policyName, 'row' => [
            'stage' => $stage, 'target_us' => $seconds * 1_000_000, 'clock_start_at' => $at($start), 'warned' => $warned !== null, 'warned_at' => $at($warned),
            'breached' => $breached !== null, 'breached_at' => $at($breached), 'cleared_at' => $at($met), 'pauses' => array_map(fn (array $pause): array => ['from' => $at($pause[0]), 'until' => $at($pause[1]), 'reason' => $pause[2]], $pauses),
        ]];
        if ($warned !== null) {
            $this->tell($warned, 'sla.warned', ['instance_id' => null, 'stage' => $stage, 'due_at' => null, 'late_fired' => false]);
        }
        if ($breached !== null) {
            $this->tell($breached, 'sla.breached', ['instance_id' => null, 'stage' => $stage, 'due_at' => null, 'late_fired' => false]);
        }

        return $this;
    }

    public function save(): self
    {
        if (is_array($this->row['tags'] ?? null)) {
            $this->row['tags'] = '{'.implode(',', array_filter($this->row['tags'], is_string(...))).'}';
        }
        $this->world->insert('tickets', $this->row);
        usort($this->events, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        foreach ($this->events as [$local, $name, $payload]) {
            $this->world->event($local, $name, $payload);
        }
        $instances = [];
        foreach ($this->stages as $stage) {
            $instances[$stage['policy']] ??= $this->world->insert('sla_instances', ['ticket_id' => $this->id, 'policy_id' => $stage['policy'], 'policy_snapshot' => ['name' => $stage['name']]]);
            $this->world->insert('sla_instance_stages', $stage['row'] + ['instance_id' => $instances[$stage['policy']]]);
        }

        return $this;
    }
}
