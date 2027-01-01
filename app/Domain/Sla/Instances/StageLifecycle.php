<?php

declare(strict_types=1);

namespace App\Domain\Sla\Instances;

use App\Domain\Sla\Clock\IntervalSet;
use App\Domain\Sla\Clock\SlaClock;
use App\Domain\Sla\Timers\SlaTimers;
use App\Support\Events\EventPublisher;
use Closure;
use DateTimeImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Doc 12 FR-09 / FR-10 / EC-02 / EC-03 / EC-04 / T-04 — stage arm/clear/pause/
 * retarget, and the recompute that keeps next-fire-at honest.
 *
 * - EC-02: next_response is IDEMPOTENT WHILE ARMED — the live partial unique
 *   holds the FIRST unanswered message's clock; five rapid messages change
 *   nothing.
 * - Pauses are RECORDED INTERVALS ({from, until|null, reason}) on the stage
 *   row (SS-02's checkable arithmetic); the clock library unions them (EC-04
 *   can never double-subtract). An OPEN pause stops the clock: no next-fire
 *   is armed until it closes.
 * - EC-03: retarget_remaining stores the documented formula's WHOLE record
 *   ({old_target_us, new_target_us, remaining_before_us, remaining_after_us,
 *   elapsed_at_us, at}) in `retargeted`; the effective total derives from it
 *   (target_us itself is immutable by grant — nominal history never rewrites).
 * - The unreachable pause has TWO causes: the reply window expired, or the
 *   channel is down (Doc 06 BR-07's `channel_unreachable` mark, FR-08). EVENTS
 *   open and close the recorded interval; it closes only when both are over.
 */
final class StageLifecycle
{
    /** 'slac' — beside RgOverride's and the merge's two-number locks. */
    private const LOCK_NAMESPACE = 0x736C6163;

    /** outbox.occurred_at is kept to the whole second, so a time read from it can be this much off. */
    private const ROUNDING_US = 500_000;

    /** Inside oneAtATime() no timer is set: the sweep drops a timer whose row it cannot see yet. */
    private bool $timersWait = false;

    public function __construct(
        private readonly SlaClock $clock,
        private readonly SlaTimers $timers,
        private readonly EventPublisher $events,
    ) {}

    /**
     * One change of a ticket's clocks at a time, all or nothing; then the timers, from stored rows.
     * Two changes side by side would each miss what the other one writes. An own lock, not the
     * ticket row: a breach holds its clock and then asks for the ticket.
     *
     * @param  Closure(): void  $step
     */
    public function oneAtATime(string $ticketId, Closure $step): void
    {
        $waited = $this->timersWait;
        $this->timersWait = true;
        try {
            $this->locked($ticketId, $step);
        } finally {
            $this->timersWait = $waited;
        }
        $this->locked($ticketId, fn () => $this->recomputeTicket($ticketId));
    }

    /** @param Closure(): void $step */
    private function locked(string $ticketId, Closure $step): void
    {
        DB::transaction(function () use ($ticketId, $step): void {
            DB::select('SELECT pg_advisory_xact_lock(?, hashtext(?))', [self::LOCK_NAMESPACE, $ticketId]);
            $step();
        });
    }

    /** @param array<string, array<string, int>> $targets */
    public function armStage(string $instanceId, string $stage, string $priority, array $targets, string $clockStart): void
    {
        $seconds = $targets[$priority][$stage.'_s'] ?? $targets['normal'][$stage.'_s'] ?? null;
        if (! is_int($seconds) || $seconds <= 0) {
            return; // no target for this stage at this priority — nothing arms, honestly
        }
        $tenantId = DB::table('sla_instances')->where('id', $instanceId)->value('tenant_id');
        // EC-02: the live partial unique makes re-arm a no-op — the FIRST clock stands.
        DB::table('sla_instance_stages')->insertOrIgnore([
            'id' => (string) Str::uuid7(), 'tenant_id' => $tenantId,
            'instance_id' => $instanceId, 'stage' => $stage,
            'target_us' => $seconds * 1_000_000, 'clock_start_at' => $clockStart,
        ]);
    }

    /** $occurredAt: a message that nobody answered yet. */
    public function onCustomerMessage(string $ticketId, string $occurredAt): void
    {
        $context = $this->instanceOf($ticketId);
        if ($context === null) {
            return;
        }
        [$instance, $snapshot] = $context;
        // A clock that a LATER message started, because this one was carried out late, began too late.
        $this->clear($ticketId, DB::table('sla_instance_stages')->where('instance_id', $instance->id)->whereNull('cleared_at')->where('stage', 'next_response')
            ->whereRaw("clock_start_at > ?::timestamptz + interval '500 milliseconds'", [$occurredAt]), (string) $instance->id);
        $priorityRaw = DB::table('tickets')->where('id', $ticketId)->value('priority');
        $this->armStage((string) $instance->id, 'next_response', is_string($priorityRaw) ? $priorityRaw : 'normal', $snapshot['targets'], $occurredAt);
        $this->holdIfUnreachable($ticketId, $occurredAt);
        $this->recomputeTicket($ticketId);
    }

    /** A clock that STARTS while the ticket is marked unreachable is paused from its start. */
    public function holdIfUnreachable(string $ticketId, string $from): void
    {
        if (DB::table('tickets')->where('id', $ticketId)->value('channel_unreachable') === true) {
            $this->pauseUnreachable($ticketId, $from);
        }
    }

    /**
     * A staff/AI PUBLIC reply clears first_response and next_response (FR-09) — the clocks that
     * were running when it was WRITTEN, so a repeated `message.sent` (C-09) does not stop the
     * clock of a newer customer message. A clock starts at outbox.occurred_at, which Postgres
     * rounds to the whole second: it can read half a second late, hence the allowance.
     */
    public function onStaffReply(string $ticketId, string $writtenAt): void
    {
        $context = $this->instanceOf($ticketId);
        if ($context === null) {
            return;
        }
        [$instance] = $context;
        $this->clear($ticketId, DB::table('sla_instance_stages')
            ->where('instance_id', $instance->id)->whereNull('cleared_at')
            ->whereIn('stage', ['first_response', 'next_response'])
            ->whereRaw("clock_start_at <= ?::timestamptz + interval '500 milliseconds'", [$writtenAt]), (string) $instance->id);
        $this->recomputeTicket($ticketId);
    }

    /**
     * This change and, when it is carried out late or again, every LATER one of the ticket, in order.
     * What was recorded before this change stays; from it on the clocks are worked out anew. So the
     * end is the same however late, how often and in which order the changes come (C-09).
     *
     * @param  list<array{old: string, new: string, at: string}>  $later
     */
    public function onStatusChanged(string $ticketId, string $old, string $new, string $occurredAt, array $later = []): void
    {
        $context = $this->instanceOf($ticketId);
        if ($context === null) {
            return;
        }
        [$instance, $snapshot] = $context;
        $changes = [['old' => $old, 'new' => $new, 'at' => $occurredAt], ...$later];

        // The resolution clock ends with the newest resolve and starts again with the first reopen after
        // it. The clock before keeps its own pauses; one that already runs from that reopen keeps its
        // warning and its breach too. An undone merge is closed → open without any resolve: nothing ends.
        $resolved = array_key_last(array_filter($changes, static fn (array $change): bool => $change['new'] === 'resolved'));
        $reopened = array_key_first(array_filter($changes, static fn (array $change, int $i): bool => $i > ($resolved ?? -1)
            && in_array($change['old'], ['resolved', 'closed'], true) && in_array($change['new'], ['open', 'new'], true), ARRAY_FILTER_USE_BOTH));
        $turn = 0;
        if ($resolved !== null || ($reopened !== null && $changes[$reopened]['old'] === 'resolved')) {
            $turn = $reopened ?? $resolved;
            $before = $reopened === null ? null : $changes[$reopened]['at'];
            $this->recordWaiting($ticketId, $instance->id, $snapshot['pause_conditions'], array_slice($changes, 0, $turn + 1), $before);
            $this->clear($ticketId, DB::table('sla_instance_stages')->where('instance_id', $instance->id)->whereNull('cleared_at')->where('stage', 'resolution')
                ->when($before, static fn (Builder $clock, string $time): Builder => $clock->where('clock_start_at', '<', $time)), (string) $instance->id);
        }
        if ($reopened !== null) {
            // FR-09's lifecycle read for a reopen: the resolution obligation returns,
            // its clock from the reopen instant (a fresh live row; history stands).
            $at = $changes[$reopened]['at'];
            $priorityRaw = DB::table('tickets')->where('id', $ticketId)->value('priority');
            $this->armStage($instance->id, 'resolution', is_string($priorityRaw) ? $priorityRaw : 'normal', $snapshot['targets'], $at);
            $this->holdIfUnreachable($ticketId, $at);
        }
        $this->recordWaiting($ticketId, $instance->id, $snapshot['pause_conditions'], array_slice($changes, $turn));
        $this->recomputeTicket($ticketId);
    }

    /**
     * The pauses of the waiting statuses on every live clock, from the first of these changes on.
     * A next_response clock that started later than a pause began is not stopped by it: a customer
     * who writes into a waiting ticket waits for an answer.
     *
     * @param  array<string, bool>  $toggles
     * @param  list<array{old: string, new: string, at: string}>  $changes
     * @param  string|null  $startedBefore  only the clocks that started before this time
     */
    private function recordWaiting(string $ticketId, string $instanceId, array $toggles, array $changes, ?string $startedBefore = null): void
    {
        if ($changes === []) {
            return;
        }
        $us = static fn (string $at): int => IntervalSet::us(new DateTimeImmutable($at));
        $first = $changes[0]['at'];
        $reasons = array_filter(['pending_customer', 'pending_internal'], static fn (string $reason): bool => ($toggles[$reason] ?? false) === true);
        /** @var list<array{from: string, until: ?string, reason: string}> $waiting */
        $waiting = [];
        foreach ($changes as $i => $change) {
            if (in_array($change['new'], $reasons, true)) {
                $waiting[] = ['from' => $change['at'], 'until' => $changes[$i + 1]['at'] ?? null, 'reason' => $change['new']];
            }
        }

        $waits = in_array($changes[array_key_last($changes)]['new'], $reasons, true);
        $this->told($ticketId, $instanceId, $waits ? 'paused' : 'resumed', function () use ($instanceId, $startedBefore, $us, $first, $reasons, $waiting): bool {
            $changed = false;
            $clocks = DB::table('sla_instance_stages')->where('instance_id', $instanceId)->whereNull('cleared_at')
                ->when($startedBefore, static fn (Builder $clock, string $time): Builder => $clock->where('clock_start_at', '<', $time))->get();
            /** @var object{id: string, stage: string, pauses: string, clock_start_at: string} $row */
            foreach ($clocks as $row) {
                /** @var list<array{from: string, until: ?string, reason: string}> $recorded */
                $recorded = json_decode($row->pauses, true, 8) ?: [];
                $pauses = [];
                foreach ($recorded as $pause) {
                    if (in_array($pause['reason'], $reasons, true)) {
                        if ($us($pause['from']) >= $us($first)) {
                            continue;   // worked out anew
                        }
                        if ($pause['until'] === null || $us($pause['until']) > $us($first)) {
                            $pause['until'] = $first;   // the ticket left that status here, or before
                        }
                    }
                    $pauses[] = $pause;
                }
                foreach ($waiting as $pause) {
                    if ($row->stage !== 'next_response' || $us($pause['from']) >= $us($row->clock_start_at) - self::ROUNDING_US) {
                        $pauses[] = $pause;
                    }
                }
                if ($pauses !== $recorded) {
                    $this->keepPauses($row->id, $pauses);
                    $changed = true;
                }
            }

            return $changed;
        });
    }

    /** EC-03: retarget per the SNAPSHOT's mode; `keep` records nothing and changes nothing. */
    public function onPriorityChanged(string $ticketId, string $newPriority): void
    {
        $context = $this->instanceOf($ticketId);
        if ($context === null) {
            return;
        }
        [$instance, $snapshot, $calendar] = $context;
        if ($snapshot['retarget_mode'] !== 'retarget_remaining') {
            $this->recomputeTicket($ticketId);

            return;
        }
        $rows = DB::table('sla_instance_stages')
            ->where('instance_id', $instance->id)->whereNull('cleared_at')->where('breached', false)->get();
        /** @var object{id: string, stage: string, pauses: string, retargeted: ?string, target_us: int|string, clock_start_at: string, warned: bool, breached: bool, cleared_at: ?string} $row */
        foreach ($rows as $row) {
            $newSeconds = $snapshot['targets'][$newPriority][$row->stage.'_s'] ?? null;
            if (! is_int($newSeconds) || $newSeconds <= 0) {
                continue; // the new priority draws no target for this stage — keep (stated by absence)
            }
            /** @var array{new_target_us?: int} $last */
            $last = is_string($row->retargeted) ? json_decode($row->retargeted, true, 4) : [];
            if (($last['new_target_us'] ?? (int) $row->target_us) === $newSeconds * 1_000_000) {
                continue; // on this target already: a second time would shorten what is left again (C-09)
            }
            $math = $this->timers->stageMath($row, $calendar);
            $effective = $this->effectiveTotal($row);
            $remainingBefore = max(0, $effective - $math['elapsed_us']);
            $remainingAfter = $this->clock->retargetRemaining($remainingBefore, $effective, $newSeconds * 1_000_000);
            DB::table('sla_instance_stages')->where('id', $row->id)->update([
                'retargeted' => json_encode([
                    'old_target_us' => $effective,
                    'new_target_us' => $newSeconds * 1_000_000,
                    'remaining_before_us' => $remainingBefore,
                    'remaining_after_us' => $remainingAfter,
                    'elapsed_at_us' => $math['elapsed_us'],
                    'at' => $math['now_iso'],
                ], JSON_THROW_ON_ERROR),
                'updated_at' => DB::raw('clock_timestamp()'),
            ]);
        }
        $this->recomputeTicket($ticketId);
    }

    /** The reply window expired: nobody can answer (Doc 05 FR-22). A late event is no news (C-09). */
    public function onWindowExpired(string $conversationId, string $occurredAt): void
    {
        if (DB::table('conversations')->where('id', $conversationId)->value('reply_window_state') !== 'expired') {
            return;
        }
        $ticketId = DB::table('tickets')->where('conversation_id', $conversationId)
            ->whereIn('status', ['new', 'open', 'pending_customer', 'pending_internal', 'escalated'])
            ->orderByDesc('created_at')->value('id');
        if (! is_string($ticketId)) {
            return;
        }
        $this->pauseUnreachable($ticketId, $occurredAt);
    }

    /** The account disconnected (Doc 05 FR-10): the tickets it marked cannot be answered. */
    public function onChannelLost(string $connectionId, string $occurredAt): void
    {
        /** @var list<string> $marked */
        $marked = DB::table('tickets as t')->join('conversations as c', 'c.id', '=', 't.conversation_id')
            ->where('c.business_connection_id', $connectionId)->where('t.channel_unreachable', true)
            ->whereIn('t.status', ['new', 'open', 'pending_customer', 'pending_internal', 'escalated'])
            ->pluck('t.id')->all();
        foreach ($marked as $ticketId) {
            $this->pauseUnreachable($ticketId, $occurredAt);
        }
    }

    /** The account is active again: its tickets run on, unless something still holds them. */
    public function onChannelBack(string $connectionId, string $occurredAt): void
    {
        $this->resumeReachable('c.business_connection_id', $connectionId, $occurredAt);
    }

    /** The customer wrote, or the reply window reopened: the same, for one conversation. */
    public function onConversationReachable(string $conversationId, string $occurredAt): void
    {
        $this->resumeReachable('c.id', $conversationId, $occurredAt);
    }

    private function pauseUnreachable(string $ticketId, string $from): void
    {
        $context = $this->instanceOf($ticketId);
        if ($context === null) {
            return;
        }
        [$instance, $snapshot] = $context;
        if (($snapshot['pause_conditions']['channel_unreachable'] ?? false) !== true) {
            return; // EC-10's orthogonality: the flag changes answers only where the policy says so
        }
        $this->locked($ticketId, fn () => $this->openPause($ticketId, (string) $instance->id, 'channel_unreachable', $from));
        $this->recomputeTicket($ticketId);
    }

    /**
     * Decided from the ROWS, not from the event: a late or repeated event (C-09) cannot restart
     * the clock of a ticket that is unreachable now. ANY ticket status, as the mark itself.
     *
     * Close and re-arm are ONE step: if re-arming fails, the pause must still be open for the
     * retry to find — a closed pause without a timer would never warn or breach.
     */
    private function resumeReachable(string $column, string $value, string $until): void
    {
        $paused = DB::table('sla_instances as i')
            ->join('tickets as t', 't.id', '=', 'i.ticket_id')
            ->join('conversations as c', 'c.id', '=', 't.conversation_id')
            ->where($column, $value)
            ->where('t.channel_unreachable', false)
            ->whereRaw("c.reply_window_state is distinct from 'expired'")
            ->whereExists(static fn (Builder $stage): Builder => $stage->from('sla_instance_stages as s')
                ->whereColumn('s.instance_id', 'i.id')->whereNull('s.cleared_at')
                ->whereRaw('s.pauses @> \'[{"reason":"channel_unreachable","until":null}]\'::jsonb'))
            ->pluck('i.ticket_id', 'i.id');
        /** @var string $ticketId */
        foreach ($paused as $instanceId => $ticketId) {
            $this->locked($ticketId, function () use ($instanceId, $ticketId, $until): void {
                $this->closePause($ticketId, (string) $instanceId, 'channel_unreachable', $until);
                $this->recomputeTicket($ticketId);
            });
        }
    }

    /** Recompute every live stage's next-fire and re-arm the ZSET (T-04's no-ticking law). */
    public function recomputeTicket(string $ticketId): void
    {
        if ($this->timersWait) {
            return;
        }
        $context = $this->instanceOf($ticketId);
        if ($context === null) {
            return;
        }
        [$instance, $snapshot, $calendar] = $context;
        /** @var list<object{id: string, clock_start_at: string, pauses: string, retargeted: ?string, target_us: int|string, warned: bool, breached: bool, cleared_at: ?string}> $rows */
        $rows = DB::table('sla_instance_stages')->where('instance_id', $instance->id)->whereNull('cleared_at')->get()->all();
        foreach ($rows as $row) {
            $this->timers->syncStage($row, $snapshot, $calendar);
        }
    }

    /** The EC-03-aware total: elapsed-at-retarget + remaining-after, else the nominal target. */
    /** @param object{retargeted: ?string, target_us: int|string} $row */
    public function effectiveTotal(object $row): int
    {
        if (is_string($row->retargeted)) {
            /** @var array{elapsed_at_us: int, remaining_after_us: int} $r */
            $r = json_decode($row->retargeted, true, 4);

            return $r['elapsed_at_us'] + $r['remaining_after_us'];
        }

        return (int) $row->target_us;
    }

    private function clear(string $ticketId, Builder $stages, string $instanceId): void
    {
        $this->told($ticketId, $instanceId, 'cleared', static fn (): bool => $stages->update(['cleared_at' => DB::raw('clock_timestamp()'), 'updated_at' => DB::raw('clock_timestamp()')]) > 0);
    }

    private function openPause(string $ticketId, string $instanceId, string $reason, string $from): void
    {
        $this->told($ticketId, $instanceId, 'paused', function () use ($instanceId, $reason, $from): bool {
            $changed = false;
            foreach ($this->running($instanceId) as $row) {
                /** @var list<array{from: string, until: ?string, reason: string}> $pauses */
                $pauses = json_decode($row->pauses, true, 8) ?: [];
                foreach ($pauses as $pause) {
                    if ($pause['reason'] === $reason && $pause['until'] === null) {
                        continue 2; // already open — idempotent under redelivery (C-09)
                    }
                }
                $this->keepPauses($row->id, [...$pauses, ['from' => $from, 'until' => null, 'reason' => $reason]]);
                $changed = true;
            }

            return $changed;
        });
    }

    private function closePause(string $ticketId, string $instanceId, string $reason, string $until): void
    {
        $this->told($ticketId, $instanceId, 'resumed', function () use ($instanceId, $reason, $until): bool {
            $any = false;
            foreach ($this->running($instanceId) as $row) {
                /** @var list<array{from: string, until: ?string, reason: string}> $pauses */
                $pauses = json_decode($row->pauses, true, 8) ?: [];
                $changed = false;
                foreach ($pauses as $i => $pause) {
                    // An event older than the pause did not end it (C-09): the one that did comes later.
                    if ($pause['reason'] === $reason && $pause['until'] === null
                        && new DateTimeImmutable($until) >= new DateTimeImmutable($pause['from'])) {
                        $pauses[$i]['until'] = $until;
                        $changed = true;
                    }
                }
                if ($changed) {
                    $this->keepPauses($row->id, $pauses);
                    $any = true;
                }
            }

            return $any;
        });
    }

    /** @return list<object{id: string, pauses: string}> */
    private function running(string $instanceId): array
    {
        /** @var list<object{id: string, pauses: string}> */
        return DB::table('sla_instance_stages')->where('instance_id', $instanceId)->whereNull('cleared_at')->get()->all();
    }

    /** @param list<array{from: string, until: ?string, reason: string}> $pauses */
    private function keepPauses(string $stageId, array $pauses): void
    {
        DB::table('sla_instance_stages')->where('id', $stageId)
            ->update(['pauses' => json_encode($pauses, JSON_THROW_ON_ERROR), 'updated_at' => DB::raw('clock_timestamp()')]);
    }

    /**
     * A change of the clocks and the word about it are one step. Whoever counts them hears of the reply or the new status at
     * the same time as this class does, and may look before the clock has stopped.
     *
     * @param  Closure(): bool  $change  true when a row was written
     */
    private function told(string $ticketId, string $instanceId, string $what, Closure $change): void
    {
        DB::transaction(function () use ($ticketId, $instanceId, $what, $change): void {
            if ($change()) {
                $this->events->publish('sla.stage.changed', ['tenant_id' => DB::table('sla_instances')->where('id', $instanceId)->value('tenant_id'), 'ticket_id' => $ticketId, 'instance_id' => $instanceId, 'change' => $what]);
            }
        });
    }

    /** @return array{0: object{id: string, policy_snapshot: string, calendar_snapshot: ?string}, 1: array{targets: array<string, array<string, int>>, warning_pct: int, pause_conditions: array<string, bool>, retarget_mode: string, breach_escalation: ?array{path: string, reason: string}}, 2: array{timezone: string, weekdays: array<int|string, list<array{open: string, close: string}>>, holidays: list<array{date: string, recurring: bool}>}|null}|null */
    private function instanceOf(string $ticketId): ?array
    {
        /** @var object{id: string, policy_snapshot: string, calendar_snapshot: ?string}|null $instance */
        $instance = DB::table('sla_instances')->where('ticket_id', $ticketId)->first();
        if ($instance === null) {
            return null;
        }
        /** @var array{targets: array<string, array<string, int>>, warning_pct: int, pause_conditions: array<string, bool>, retarget_mode: string, breach_escalation: ?array{path: string, reason: string}} $snapshot */
        $snapshot = json_decode($instance->policy_snapshot, true, 16, JSON_THROW_ON_ERROR);
        /** @var array{timezone: string, weekdays: array<int|string, list<array{open: string, close: string}>>, holidays: list<array{date: string, recurring: bool}>}|null $calendar */
        $calendar = $instance->calendar_snapshot === null ? null : json_decode($instance->calendar_snapshot, true, 16, JSON_THROW_ON_ERROR);
        $calendar = is_array($calendar) ? $calendar : null;

        return [$instance, $snapshot, $calendar];
    }
}
