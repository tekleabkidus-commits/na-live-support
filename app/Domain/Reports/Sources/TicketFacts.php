<?php

declare(strict_types=1);

namespace App\Domain\Reports\Sources;

use App\Domain\Reports\Store\Fact;
use App\Domain\Reports\Store\ReportClock;
use App\Domain\Reports\Support\Cast;
use App\Domain\Routing\Estimator\BandMapper;
use App\Domain\Sla\Clock\IntervalSet;
use App\Domain\Tickets\Transitions\TicketStatus;
use App\Support\Tenancy\TenantContext;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;

/**
 * Everything one ticket stands for in the reports: its life (Doc 06), its waits (Doc 11) and its SLA stages (Doc 12).
 *
 * The rules that change a number, in one place:
 *  - spam and test traffic give NO fact at all (BR-02, NFR-07) — an unmark derives them again (EC-03);
 *  - a ticket merged away was superseded: it stays a contact, but it is not resolved, closed or timed (EC-02, A-13);
 *  - every fact carries the department, queue, holder, teams and priority of its own moment (EC-04).
 */
final class TicketFacts implements FactSource
{
    public const TYPE = 'ticket';

    /** Doc 08's own window for "the same customer again". */
    public const REPEAT_DAYS = 30;

    public function __construct(private readonly EventTime $time, private readonly ReportClock $clock, private readonly BandMapper $bands, private readonly TenantContext $context) {}

    public function type(): string
    {
        return self::TYPE;
    }

    public function allIdsSql(): string
    {
        return 'SELECT id::text FROM tickets WHERE tenant_id = ?';
    }

    public function within(): string
    {
        return ' AND created_at < ?::timestamptz AND coalesce(greatest(updated_at, last_status_changed_at), created_at) >= ?::timestamptz';
    }

    public function facts(string $sourceId): array
    {
        $life = TicketTimeline::load($sourceId, $this->time);
        if ($life === null || $life->excluded) {
            return [];
        }

        return [
            ...$this->lifecycle($life),
            ...$this->replies($life),
            ...$this->queue($life),
            ...$this->backlog($life),
            ...$this->contacts($life),
            ...$this->sla($life),
        ];
    }

    /** @return list<Fact> */
    private function lifecycle(TicketTimeline $life): array
    {
        $merged = $life->row->merged_into !== null;
        $facts = [new Fact('ticket.created', (int) $life->row->created_us, ...$life->dims((int) $life->row->created_us), dims: ['source' => $life->row->source])];
        $resolver = null;
        $lastResolved = null;
        foreach ($life->events as $event) {
            $us = max($event['us'], (int) $life->row->created_us);
            $payload = $event['payload'];
            $actorId = Cast::str($payload['actor_id'] ?? null);
            switch ($event['name']) {
                case 'ticket.resolved':
                    $resolver = Cast::str($payload['actor_type'] ?? null) === 'ai' ? 'ai' : 'human';
                    $holder = $life->at($us)['assignee'] ?? (Cast::str($payload['actor_type'] ?? null) === 'staff' ? $actorId : null);
                    $lastResolved = ['us' => $us, 'agent' => $holder, 'by' => $resolver];
                    if (! $merged) {
                        $facts[] = new Fact('ticket.resolved', $us, ...$life->dims($us, $holder), dims: ['by' => $resolver]);
                    }
                    break;
                case 'ticket.reopened':
                    if (! $merged) {
                        // The reopening is counted against the resolution that did not last.
                        $facts[] = new Fact('ticket.reopened', $us, ...$life->dims($us, $lastResolved['agent'] ?? null), dims: ['by' => $lastResolved['by'] ?? 'human']);
                    }
                    break;
                case 'ticket.closed':
                    $facts[] = new Fact('ticket.closed', $us, ...$life->dims($us));
                    break;
                case 'ticket.escalated':
                    $facts[] = new Fact('ticket.escalated', $us, ...$life->dims($us), dims: ['path' => Cast::str($payload['path'] ?? null)]);
                    break;
                case 'ticket.merged':
                    if ($merged) {
                        $facts[] = new Fact('ticket.merged', $us, ...$life->dims($us));
                    }
                    break;
                case 'ticket.transferred':
                    $facts[] = new Fact('ticket.transferred', $us, ...$life->dims($us));
                    break;
                case 'rescue.flagged':
                    $facts[] = new Fact('ticket.rescued', $us, ...$life->dims($us), dims: ['reason' => Cast::str($payload['reason'] ?? null)]);
                    break;
                case 'routing.starvation_boosted':
                    $facts[] = new Fact('queue.starved', $us, ...$life->dims($us));
                    break;
                case 'macro.used':
                    $facts[] = new Fact('macro.used', $us, ...$life->dims($us), dims: ['macro' => Cast::str($payload['macro_id'] ?? null)]);
                    break;
                case 'automation.rule.executed':
                    if (($payload['matched'] ?? null) === true) {
                        $facts[] = new Fact('automation.ran', $us, ...$life->dims($us), dims: ['rule' => Cast::str($payload['rule_id'] ?? null)]);
                    }
                    break;
            }
        }

        // FR-24: a reopening clears resolved_at until the ticket is resolved again, so only the resolution that stands is timed.
        if (! $merged && $life->row->resolved_us !== null && $lastResolved !== null) {
            $us = (int) $life->row->resolved_us;
            $facts = [...$facts, ...$this->durations('ticket.resolution', $life, $us, $life->dims($us, $lastResolved['agent']), ['by' => $lastResolved['by']])];
        }

        return $facts;
    }

    /**
     * First reply, and who worked on the ticket.
     *
     * @return list<Fact>
     */
    private function replies(TicketTimeline $life): array
    {
        $facts = [];
        $end = $this->endsAt($life);
        /** @var list<object{author_id: ?string, us: int|string}> $authors */
        $authors = DB::select('SELECT author_id, min('.EventTime::us('created_at').") AS us FROM messages
             WHERE conversation_id = ? AND direction = 'out' AND author_type = 'agent' AND NOT is_internal
               AND created_at >= 'epoch'::timestamptz + ? * interval '1 microsecond'".($end === null ? '' : " AND created_at <= 'epoch'::timestamptz + {$end} * interval '1 microsecond'").'
             GROUP BY author_id ORDER BY 2', [$life->row->conversation_id, (int) $life->row->created_us]);
        foreach ($authors as $author) {
            $facts[] = new Fact('ticket.handled', (int) $author->us, ...$life->dims((int) $author->us, $author->author_id));
        }
        if ($life->row->first_reply_us !== null) {
            $us = (int) $life->row->first_reply_us;
            $facts = [...$facts, ...$this->durations('ticket.first_reply', $life, $us, $life->dims($us, $authors[0]->author_id ?? null))];
        }

        return $facts;
    }

    /**
     * A duration from the opening of the ticket, on both clocks (FR-01: two distinct keys, never swapped).
     *
     * @param  array{departmentId: ?string, queueId: ?string, teamIds: list<string>, agentId: ?string, channel: ?string, language: ?string, priority: ?string, tags: list<string>, rg: bool, ticketId: string, conversationId: string, refType: string, refId: string}  $dims
     * @param  array<string, string|int|bool|null>  $extra
     * @return list<Fact>
     */
    private function durations(string $fact, TicketTimeline $life, int $untilUs, array $dims, array $extra = []): array
    {
        $from = (int) $life->row->created_us;
        $business = $this->time->businessSeconds($dims['departmentId'], $from, $untilUs);

        return [
            new Fact($fact, $untilUs, round(max(0, $untilUs - $from) / 1_000_000), ...$dims, dims: $extra),
            new Fact($fact.'_bh', $untilUs, (float) $business['seconds'], ...$dims, dims: $extra + ['calendar' => $business['calendar']]),
        ];
    }

    /**
     * Into the queue, out of it, and the wait between (queued → assigned).
     *
     * @return list<Fact>
     */
    private function queue(TicketTimeline $life): array
    {
        $facts = [];
        $since = null;
        $queue = null;
        /** @var array<string, string> $bands */
        $bands = [];
        /** @var object{band: string, queue_id: string, us: int|string} $row */
        foreach (DB::select('SELECT band, queue_id, '.EventTime::us('shown_at').' AS us FROM report_wait_estimates WHERE ticket_id = ? ORDER BY shown_at', [$life->row->id]) as $row) {
            $bands[$row->queue_id] = $row->band;
        }
        $states = $life->states;
        foreach ($states as $state) {
            $waits = $state['queue'] !== null && $state['assignee'] === null && $this->isOpen($state['status']);
            if ($queue !== null && $since !== null && (! $waits || $state['queue'] !== $queue)) {
                $reason = match (true) {
                    $state['assignee'] !== null => 'assigned',
                    ! $this->isOpen($state['status']) => 'ended',
                    default => 'moved',
                };
                $dims = $life->dims($state['us'], null, $state);
                $dims['queueId'] = $queue;
                $dims['departmentId'] = $this->time->departmentOfQueue($queue) ?? $dims['departmentId'];
                $facts[] = new Fact('queue.out', $state['us'], ...$dims, dims: ['reason' => $reason]);
                if ($reason === 'assigned') {
                    $facts[] = new Fact('queue.wait', $state['us'], round(($state['us'] - $since) / 1_000_000), ...$dims, dims: ['band' => $bands[$queue] ?? null, 'kept' => $this->kept($bands[$queue] ?? null, $state['us'] - $since)]);
                }
                $queue = $since = null;
            }
            if ($waits && $queue === null) {
                $queue = $state['queue'];
                $since = $state['us'];
                $facts[] = new Fact('queue.in', $since, ...$life->dims($since, null, $state));
            }
        }

        return $facts;
    }

    /** Was it true what the customer was told (B5-K10)? "Over an hour" is not true for somebody who was served sooner. */
    private function kept(?string $band, int $waitedUs): ?bool
    {
        $minutes = $this->bands->thresholds();

        return match ($band) {
            'short' => $waitedUs <= $minutes['short'] * 60_000_000,
            'medium' => $waitedUs <= $minutes['medium'] * 60_000_000,
            'long' => $waitedUs > 3_600_000_000,
            default => null,
        };
    }

    /**
     * +1 when the ticket joins the open work, −1 when it leaves it or changes hands, so the open work of any moment —
     * by queue, holder or age — is a plain sum up to that moment. `opened` is the local day it was opened (age profile).
     *
     * @return list<Fact>
     */
    private function backlog(TicketTimeline $life): array
    {
        $opened = (new DateTimeImmutable('@'.intdiv((int) $life->row->created_us, 1_000_000)))->setTimezone(new DateTimeZone($this->clock->timezone()))->format('Y-m-d');
        $facts = [];
        $held = null;
        foreach ($life->states as $state) {
            $open = $this->isOpen($state['status']);
            $key = $open ? json_encode([$state['department'], $state['queue'], $state['assignee'], $state['priority']]) : null;
            if ($held !== null && $held['key'] !== $key) {
                $facts[] = new Fact('ticket.open', $state['us'], -1.0, ...$held['dims'], dims: ['opened' => $opened]);
                $held = null;
            }
            if ($open && $held === null) {
                $dims = $life->dims($state['us'], null, $state);
                $facts[] = new Fact('ticket.open', $state['us'], 1.0, ...$dims, dims: ['opened' => $opened]);
                $held = ['key' => $key, 'dims' => $dims];
            }
        }

        return $facts;
    }

    /**
     * P15-7: the same customer again within 30 days after a resolution — a new ticket, or this one reopened.
     *
     * @return list<Fact>
     */
    private function contacts(TicketTimeline $life): array
    {
        $facts = [];
        $created = (int) $life->row->created_us;
        $window = self::REPEAT_DAYS * 86_400_000_000;
        $before = DB::selectOne("SELECT 1 AS yes FROM tickets t JOIN events e ON e.tenant_id = t.tenant_id AND e.name = 'ticket.resolved' AND coalesce(e.payload->>'ticket_id', e.payload->>'source_ticket_id') = t.id::text
             WHERE t.tenant_id = ? AND t.conversation_id IN (SELECT c.id FROM conversations c WHERE c.tenant_id = t.tenant_id AND c.customer_id = ?) -- tickets have no index on the customer, chats do
               AND t.customer_id = ? AND t.id <> ? AND t.merged_into IS NULL AND t.status <> 'spam'
               AND e.occurred_at < 'epoch'::timestamptz + ? * interval '1 microsecond' AND e.occurred_at >= 'epoch'::timestamptz + ? * interval '1 microsecond' LIMIT 1",
            [$this->context->tenantId(), $life->row->customer_id, $life->row->customer_id, $life->row->id, $created, $created - $window]);
        if ($before !== null && $life->row->origin_ticket_id === null) {
            $facts[] = new Fact('customer.repeat', $created, ...$life->dims($created), dims: ['kind' => 'new_ticket']);
        }
        $resolvedAt = null;
        foreach ($life->named('ticket.resolved', 'ticket.reopened') as $event) {
            if ($event['name'] === 'ticket.resolved') {
                $resolvedAt = $event['us'];
            } elseif ($resolvedAt !== null && $window >= $event['us'] - $resolvedAt && $life->row->merged_into === null) {
                $facts[] = new Fact('customer.repeat', $event['us'], ...$life->dims($event['us']), dims: ['kind' => 'reopened']);
            }
        }

        return $facts;
    }

    /**
     * Doc 12's own rows, counted: the clock arithmetic stays the SLA library's (§3).
     *
     * @return list<Fact>
     */
    private function sla(TicketTimeline $life): array
    {
        /** @var list<object{stage: string, policy_id: string, policy: ?string, start_us: int|string, target_us: int|string, warned_us: int|string|null, breached: bool, breached_us: int|string|null, cleared_us: int|string|null, pauses: string}> $stages */
        $stages = DB::select("SELECT s.stage, i.policy_id, i.policy_snapshot->>'name' AS policy, s.target_us, s.breached, s.pauses, "
            .EventTime::us('s.clock_start_at').' AS start_us, '.EventTime::us('s.warned_at').' AS warned_us, '.EventTime::us('s.breached_at').' AS breached_us, '.EventTime::us('s.cleared_at').' AS cleared_us
              FROM sla_instance_stages s JOIN sla_instances i ON i.id = s.instance_id WHERE i.ticket_id = ? ORDER BY s.clock_start_at, s.id', [$life->row->id]);
        $facts = [];
        foreach ($stages as $stage) {
            $dims = ['stage' => $stage->stage, 'policy' => $stage->policy_id];
            $warned = $stage->warned_us === null ? null : (int) $stage->warned_us;
            if ($warned !== null) {
                $facts[] = new Fact('sla.warned', $warned, ...$life->dims($warned), dims: $dims);
            }
            if ($stage->breached && $stage->breached_us !== null) {
                $us = (int) $stage->breached_us;
                $facts[] = new Fact('sla.breached', $us, ...$life->dims($us), dims: $dims);
                $facts[] = new Fact('sla.time_to_breach', $us, round(max(0, $us - (int) $stage->start_us) / 1_000_000), ...$life->dims($us), dims: $dims);
                if ($warned !== null) {
                    $facts[] = new Fact('sla.warning_ended', $us, ...$life->dims($us), dims: $dims + ['saved' => false]);
                }
            } elseif ($stage->cleared_us !== null) {
                $us = (int) $stage->cleared_us;
                $facts[] = new Fact('sla.met', $us, ...$life->dims($us), dims: $dims);
                if ($warned !== null) {
                    $facts[] = new Fact('sla.warning_ended', $us, ...$life->dims($us), dims: $dims + ['saved' => true]);
                }
            }
            $held = new IntervalSet;
            foreach ($this->pauses($stage->pauses) as $pause) {
                // Two reasons can hold one clock at once; it stands still only once (Doc 12 EC-04). The first one has the time.
                $own = (new IntervalSet([[$pause['from'], $pause['until']]]))->subtract($held);
                if (! $own->isEmpty()) {
                    $facts[] = new Fact('sla.paused', $pause['until'], round($own->totalMicroseconds() / 1_000_000), ...$life->dims($pause['until']), dims: $dims + ['reason' => $pause['reason']]);
                }
                $held = $held->union($own);
            }
            $ended = $stage->breached_us ?? $stage->cleared_us;
            if ($ended !== null && (int) $ended > (int) $stage->start_us) {
                $us = (int) $ended;
                $elapsed = $us - (int) $stage->start_us;
                $facts[] = new Fact('sla.elapsed', $us, round($elapsed / 1_000_000), ...$life->dims($us), dims: $dims);
                $facts[] = new Fact('sla.held', $us, round($held->clip((int) $stage->start_us, $us)->totalMicroseconds() / 1_000_000), ...$life->dims($us), dims: $dims);
            }
        }

        return $facts;
    }

    /** @return list<array{from: int, until: int, reason: ?string}> the finished pauses of one stage, the earliest first */
    private function pauses(string $json): array
    {
        $out = [];
        $pauses = json_decode($json, true);
        foreach (is_array($pauses) ? $pauses : [] as $pause) {
            $pause = is_array($pause) ? $pause : [];
            $from = $this->instant($pause['from'] ?? null);
            $until = $this->instant($pause['until'] ?? null);
            if ($from !== null && $until !== null && $until > $from) {
                $out[] = ['from' => $from, 'until' => $until, 'reason' => Cast::str($pause['reason'] ?? null)];
            }
        }
        usort($out, static fn (array $a, array $b): int => $a['from'] <=> $b['from']);

        return $out;
    }

    private function instant(mixed $value): ?int
    {
        return is_string($value) ? (int) (new DateTimeImmutable($value))->format('Uu') : null;
    }

    private function endsAt(TicketTimeline $life): ?int
    {
        $last = $life->states[count($life->states) - 1];

        return in_array($last['status'], [TicketStatus::Closed->value, TicketStatus::Spam->value], true) ? $last['us'] + 1_000_000 : null;
    }

    private function isOpen(string $status): bool
    {
        return TicketStatus::tryFrom($status)?->isOpenFamily() ?? false;
    }
}
