<?php

declare(strict_types=1);

namespace App\Domain\Notifications;

use App\Domain\Org\Membership\EffectiveMembers;
use App\Models\User;
use App\Support\Notifications\NotificationCategories;
use App\Support\Values\Scalar;
use Illuminate\Support\Facades\DB;

/**
 * Who hears about an event that no other document already delivers (Doc 16 FR-09; H-09 to H-13).
 * The events the inbox already reads keep their people in ListProjector; both hand them to the gate.
 *
 * Never the person who did it, never somebody outside the reach of their role: a supervisor hears
 * about the departments they may see and no other (Doc 11 SEC-01).
 *
 * @phpstan-type Notice array{user: string, category: string, facts: array<string, mixed>, ticket: ?string}
 */
final class Recipients
{
    public function __construct(private readonly NotificationGate $gate, private readonly EffectiveMembers $members) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return list<Notice>
     */
    public function of(string $event, array $payload): array
    {
        $get = static fn (string $key): string => Scalar::text($payload[$key] ?? '');
        $ticket = $get('ticket_id') === '' ? null : $get('ticket_id');

        return match ($event) {
            'sla.warned', 'sla.breached' => $this->sla($event === 'sla.breached', $get('stage'), $ticket),
            'ticket.reopened' => $this->one($get('assignee_id'), 'notify.inbox.reopened', [], $ticket),
            'ticket.deescalated' => $this->one($this->assignee($ticket), 'notify.inbox.escalation', ['kind' => 'back'], $ticket, $get('actor_id')),
            'ticket.escalation_rerouted' => $this->one($get('notify_user_id'), 'notify.inbox.escalation', ['kind' => 'rerouted'], $ticket),
            'ticket.follower_added' => $this->one($get('user_id'), 'notify.inbox.follower', ['kind' => 'added'], $ticket, $get('by')),
            'queue.temporary_grant.created' => $this->pullIn($get('queue_id'), $get('user_id')),
            'rescue.flagged' => $this->supervisors($this->departmentOfTicket($ticket), 'notify.routing.rescue_flagged', ['kind' => $get('reason')], $ticket),
            'rescue.auto_returned' => $this->supervisors($this->departmentOfTicket($ticket), 'notify.routing.rescue_flagged', ['kind' => 'returned'], $ticket),
            'routing.no_skill_match' => $this->supervisors($this->departmentOfQueue($get('queue_id')), 'notify.routing.no_skill_match', ['queue_id' => $get('queue_id'), 'count' => $get('waiting_count')]),
            'automation.notify.requested' => $this->rule($payload, $ticket),
            'automation.loop_guard.tripped' => $this->holders('automation.rules.edit', 'notify.automation.problem', ['kind' => 'guard', 'rule_id' => $get('rule_id')]),
            'automation.webhook.disabled' => $this->holders('automation.rules.edit', 'notify.automation.problem', ['kind' => 'webhook', 'rule_id' => $get('rule_id')]),
            'sms.gateway.health_changed' => $this->holders('sms.gateways.manage', 'notify.sms.gateway_health', ['kind' => $get('new_health'), 'gateway_id' => $get('gateway_id')]),
            'sms.cost.threshold' => $this->holders('sms.gateways.manage', 'notify.sms.cost_threshold', ['spend' => $get('spend'), 'threshold' => $get('threshold'), 'currency' => $get('currency')]),
            'sms.broadcast.completed', 'sms.broadcast.canceled' => $this->one($get('actor_id'), 'notify.sms.broadcast_finished', [
                'kind' => $event === 'sms.broadcast.canceled' ? 'stopped' : '', 'ok' => $get('sent'), 'failed' => $get('failed'),
            ], null),
            // Seen again is good news that nobody waited for; gone is what somebody has to repair.
            'branding.sender_state_changed' => $get('new_state') === 'lapsed' ? $this->holders('branding.edit', 'notify.workspace.sender', ['domain' => $get('domain')]) : [],
            'tenant.quota_threshold_reached' => $this->quota($get('quota'), '', $get('threshold_percent')),
            'tenant.quota_exceeded' => $this->quota($get('quota'), 'full', '100'),
            default => [],
        };
    }

    /** @return list<Notice> */
    private function sla(bool $missed, string $stage, ?string $ticket): array
    {
        $facts = ['kind' => $missed ? 'missed' : 'soon', 'stage' => $stage];
        $assignee = $this->assignee($ticket);
        $own = $this->one($assignee, 'notify.inbox.sla_warning', $facts, $ticket);

        // A missed one is the supervisor's as well: they are the ones who can still move people.
        return $missed ? [...$own, ...$this->supervisors($this->departmentOfTicket($ticket), 'notify.inbox.sla_warning', $facts, $ticket, $assignee)] : $own;
    }

    /** @return list<Notice> */
    private function pullIn(string $queueId, string $userId): array
    {
        $notices = $this->one($userId, 'notify.inbox.pulled_in', ['queue_id' => $queueId], null);
        $again = app(\App\Domain\Routing\Temporary\PullIn::class)->recurrenceHint($queueId, $userId) !== null;

        return $again ? [...$notices, ...$this->supervisors($this->departmentOfQueue($queueId), 'notify.routing.pull_in_recurring', ['queue_id' => $queueId, 'person_id' => $userId], null, $userId)] : $notices;
    }

    /**
     * What an operator's rule names is checked here once more: only people who are here, only a category that exists.
     *
     * @param  array<string, mixed>  $payload
     * @return list<Notice>
     */
    private function rule(array $payload, ?string $ticket): array
    {
        $category = Scalar::text($payload['category'] ?? '');
        $people = array_values(array_filter(is_array($payload['user_ids'] ?? null) ? $payload['user_ids'] : [], is_string(...)));
        $here = $people === [] ? [] : DB::table('users')->whereIn('id', $people)->whereNull('disabled_at')->pluck('id')->all();
        $notices = [];
        foreach ($here as $user) {
            $notices[] = ['user' => Scalar::text($user), 'category' => NotificationCategories::has($category) ? $category : 'notify.automation.rule', 'facts' => ['rule_id' => Scalar::text($payload['rule_id'] ?? '')], 'ticket' => $ticket];
        }

        return $notices;
    }

    /** @return list<Notice> once a day for each quota: a full one refuses many requests, and that is one piece of news */
    private function quota(string $quota, string $kind, string $percent): array
    {
        $category = $quota === 'ai_tokens_per_day' ? 'notify.ai.quota_80' : 'notify.workspace.quota';
        $told = DB::table('inbox_notifications')->where('category', $category)->whereRaw("payload->>'quota' = ? AND payload->>'kind' = ?", [$quota, $kind])
            ->whereRaw("created_at > clock_timestamp() - interval '1 day'")->exists();

        return $told ? [] : $this->holders('settings.edit', $category, ['kind' => $kind, 'quota' => $quota, 'percent' => $percent]);
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return list<Notice>
     */
    private function one(string $user, string $category, array $facts, ?string $ticket, string $did = ''): array
    {
        $here = $user !== '' && $user !== $did && DB::table('users')->where('id', $user)->whereNull('disabled_at')->exists();

        return $here ? [['user' => $user, 'category' => $category, 'facts' => $facts, 'ticket' => $ticket]] : [];
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return list<Notice>
     */
    private function holders(string $permission, string $category, array $facts): array
    {
        return array_map(static fn (User $u): array => ['user' => $u->identifier(), 'category' => $category, 'facts' => $facts, 'ticket' => null], $this->gate->holders($permission));
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return list<Notice>
     */
    private function supervisors(?string $department, string $category, array $facts, ?string $ticket = null, string $except = ''): array
    {
        $notices = [];
        foreach ($this->gate->holders('reports.supervisor.live', array_filter([$except])) as $user) {
            if ($department === null || $this->members->reaches($user, $department)) {
                $notices[] = ['user' => $user->identifier(), 'category' => $category, 'facts' => $facts, 'ticket' => $ticket];
            }
        }

        return $notices;
    }

    private function assignee(?string $ticket): string
    {
        return $ticket === null ? '' : Scalar::text(DB::table('tickets')->where('id', $ticket)->value('assignee_id'));
    }

    private function departmentOfTicket(?string $ticket): ?string
    {
        $id = $ticket === null ? null : DB::table('tickets')->where('id', $ticket)->value('department_id');

        return is_string($id) ? $id : null;
    }

    private function departmentOfQueue(string $queue): ?string
    {
        $id = DB::table('queues')->where('id', $queue)->value('department_id');

        return is_string($id) ? $id : null;
    }
}
