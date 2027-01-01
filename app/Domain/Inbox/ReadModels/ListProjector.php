<?php

declare(strict_types=1);

namespace App\Domain\Inbox\ReadModels;

use App\Domain\Inbox\Realtime\CountPusher;
use App\Domain\Inbox\Realtime\ViewDeltaPusher;
use App\Domain\Inbox\Views\SavedViewFilters;
use App\Domain\Inbox\Views\SavedViews;
use App\Domain\Inbox\Views\ViewVariants;
use App\Domain\Notifications\NotificationGate;
use App\Domain\Routing\Rescue\RescueFlags;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The list-projector (Doc 07 T-01, R-01's "hardest engineering in the
 * series" — kept boring on purpose): an event is a TRIGGER naming which
 * tickets to recompute; every value comes from the canonical rows
 * (TicketListItems::recompute), and view membership is re-evaluated from the
 * fresh row against SystemViews' definitions. Redelivery recomputes the same
 * state — C-09 BY CONSTRUCTION (proven, and sabotaged, in
 * ListProjectorTest). Since step 3 every membership change ALSO publishes a
 * T-02 view delta (add|patch|remove with the integer-µs sort_key and a row
 * patch) plus the debounced T-03 count push — ephemeral protocol v:1 through
 * ViewDeltaPusher, never the outbox (the RealtimePusher distinction).
 *
 * Membership sync per apply:
 *  - my_open:{user}: the OLD row's assignee (read before recompute) loses
 *    the ticket when it no longer qualifies; the new assignee gains it.
 *  - unassigned / sla_at_risk / expiring_windows / rescue (base sets):
 *    add-or-remove from the fresh row's predicate result.
 *  - following:{user}: synced from ticket_followers truth (the follower
 *    events name the user; activity events rescore every follower's entry).
 *  - mentions:{user}: note.mentioned mints the bell row (insertOrIgnore
 *    against the event-dedupe index — C-09 as physics) and adds membership;
 *    resolution (A-32) clears it via read_at + zrem (steps 9/12 wire the
 *    doors; markResolved() is the one they call).
 *
 * @phpstan-import-type ListItemRow from TicketListItems
 */
final class ListProjector
{
    /** Advisory-lock namespaces: "tklr" (one ticket's row and lists) and "cust" (one customer's group flags). */
    public const TICKET_LOCK = 0x746B6C72;

    public const CUSTOMER_LOCK = 0x63757374;

    public function __construct(
        private readonly TicketListItems $items,
        private readonly ViewZsets $zsets,
        private readonly ViewDeltaPusher $pusher,
        private readonly CountPusher $counts,
        private readonly ViewVariants $variants,
        private readonly SavedViews $savedViews,
        // S09 packet 2 (countersigned core edit): the ai.* bell arms resolve
        // their recipients by live verdict — never a cached holder list.
        private readonly \App\Support\Rbac\CapabilityMapProvider $verdicts,
        private readonly FailedReplies $failedReplies,
        private readonly RescueFlags $rescueFlags,
        private readonly NotificationGate $gate,
        private readonly \App\Domain\Ai\DecisionLog\DecisionLogScope $decisions,
    ) {}

    /**
     * @param  object{id: string, tenant_id: string, name: string, payload: string}  $event
     */
    public function applyEvent(object $event): void
    {
        /** @var array<string, mixed> $payload */
        $payload = (array) json_decode($event->payload, true, 64, JSON_THROW_ON_ERROR);
        $name = $event->name;

        if ($name === 'note.mentioned') {
            $this->applyMention($event->id, $payload);

            return;
        }

        // FR-26's bell fanout (S07 step 12): per-user notification ROWS from
        // existing events — no new event (the approved plan's own words).
        // Rides the same consumer transaction as the list projection; the
        // per-user event-dedupe unique index makes redelivery a no-op (C-09,
        // the mention row's established physics). sla_warning has NO producer
        // until Doc 12 — its rows are fixtures (the category closes the set).
        $this->mintBellRows($event->id, $name, $payload);

        if ($name === 'telegram.connection.notified') {
            return; // Doc 05 FR-09: a bell only — it names no ticket
        }

        // T-04's event-driven indexer: a SEPARATE queued job per affected
        // ticket (FS-03 isolation — a search outage must never fail the list
        // projection riding this same event). Message events also carry
        // their body to the messages index.
        $messageId = in_array($name, ['message.received', 'message.sent'], true) && isset($payload['message_id']) && is_string($payload['message_id'])
            ? $payload['message_id']
            : null;

        // P-C2 (S11 step 9): the two rescue arms — the event names the ticket; membership from the rows.
        if (in_array($name, ['rescue.flagged', 'rescue.auto_returned'], true)) {
            $flagged = $payload['ticket_id'] ?? null;
            if (is_string($flagged)) {
                $this->recomputeTicket($flagged);
            }

            return;
        }

        if (in_array($name, ['telegram.connection.revoked', 'telegram.connection.active'], true)) {
            // The Doc 05 writer already flipped tickets.channel_unreachable in
            // its own transaction; re-sync every affected ticket from truth.
            foreach ($this->rescueAffectedTickets($payload) as $ticketId) {
                $this->recomputeTicket($ticketId);
            }

            return;
        }

        // A staff reply failed, entered the lane (sent again, or a newer one) or was canceled in it: the rows that
        // carry the mark, and those that should, are read again. None of this changes what search finds.
        if (in_array($name, ['message.failed', 'message.queued', 'message.canceled'], true)) {
            $conversationId = self::str($payload, 'conversation_id');
            /** @var list<string> $marked */
            $marked = DB::table('ticket_list_items')->where('conversation_id', $conversationId)->where('reply_failed', true)->pluck('ticket_id')->all();
            foreach (array_unique([...$marked, ...$this->failedReplies->ticketsIn($conversationId)]) as $ticketId) {
                $this->recomputeTicket($ticketId);
            }

            return;
        }

        // Doc 04 BR-03 / FR-21: the thread shows the present text, or none. So do the rows of this conversation and
        // the search.
        if (in_array($name, ['message.edited', 'message.deleted'], true)) {
            /** @var list<string> $rows */
            $rows = DB::table('ticket_list_items')->where('conversation_id', self::str($payload, 'conversation_id'))->pluck('ticket_id')->all();
            foreach ($rows as $ticketId) {
                $this->rereadText($ticketId);
            }
            dispatch(new \App\Jobs\Inbox\FollowSearchMessages($event->tenant_id, [self::str($payload, 'message_id')]));

            return;
        }

        $this->rescueFlags->settle($event->id, $name, $payload); // before the rows are read: the Rescue list follows the flag
        $affected = $this->affectedTicketIds($name, $payload);
        foreach ($affected as $ticketId) {
            $this->recomputeTicket($ticketId);
            dispatch(new \App\Jobs\Inbox\IndexSearchDocuments($event->tenant_id, $ticketId, $messageId));
        }

        // Doc 05 FR-10: a customer message can end the "channel unreachable" mark of EVERY ticket of
        // the conversation, not only the open one — rows still showing it are read again. A reply from
        // the owner's phone (Doc 05 FR-11) ends the "reply failed" mark the same way.
        if ($name === 'message.received') {
            /** @var list<string> $marked */
            $marked = DB::table('ticket_list_items')->where('conversation_id', self::str($payload, 'conversation_id'))
                ->whereNotIn('ticket_id', $affected)
                ->where(fn (Builder $row): Builder => $row->where('channel_unreachable', true)->orWhere('reply_failed', true))->pluck('ticket_id')->all();
            foreach ($marked as $ticketId) {
                $this->recomputeTicket($ticketId);
            }
        }
    }

    /**
     * Recompute one ticket's row and re-evaluate every membership it touches.
     *
     * ONE WORKER AT A TIME per ticket, from the first read to the last list (ListLock): of two
     * that read the ticket at different moments, the later one also writes later. Nobody holds
     * two ticket locks: the siblings' turn comes after this ticket's lock is given back, so
     * there is no order in which two workers could block each other.
     */
    public function recomputeTicket(string $ticketId, bool $withGroup = true): void
    {
        $ticketId = strtolower($ticketId); // the database does not care, a lock and a Redis member do
        $siblings = [];
        try {
            ListLock::hold(self::TICKET_LOCK, $ticketId, function () use ($ticketId, $withGroup, &$siblings): void {
                $this->recomputeAlone($ticketId, $withGroup, $siblings);
            });
        } finally {
            // Also when this ticket's own lists failed: the flags are written, and a retry finds no change.
            foreach ($siblings as $siblingTicketId) {
                $this->recomputeTicket($siblingTicketId, withGroup: false);
            }
        }
    }

    /** A message was edited or deleted: the row follows, at its old place. An edit is no activity. */
    public function rereadText(string $ticketId): void
    {
        ListLock::hold(self::TICKET_LOCK, $ticketId, function () use ($ticketId): void {
            $siblings = [];
            $this->recomputeAlone($ticketId, withGroup: false, siblings: $siblings, keepPlace: true);
        });
    }

    /** @param  list<string>  $siblings  out: the customer's other tickets whose flags changed */
    private function recomputeAlone(string $ticketId, bool $withGroup, array &$siblings, bool $keepPlace = false): void
    {
        /** @var object{assignee_id: string|null}|null $before */
        $before = DB::table('ticket_list_items')->where('ticket_id', $ticketId)->select('assignee_id')->first();

        $row = $this->items->recompute($ticketId, $keepPlace);
        if ($row === null) {
            return;
        }

        // Doc 05 EC-04 (the closing row, step 9): the customer-group flags —
        // dual_channel on every open-family row of a customer running TWO
        // conversations, older_channel_activity on the rows that are NOT the
        // customer's freshest conversation. Group first, so this ticket's own
        // deltas below carry fresh flags; siblings whose flags flipped are
        // re-synced WITHOUT re-grouping (the depth guard — a group of N needs
        // exactly one group pass).
        if ($withGroup) {
            $siblings = $this->recomputeCustomerGroup($row);
            /** @var ListItemRow|null $reread */
            $reread = DB::table('ticket_list_items')->where('ticket_id', $ticketId)->first();
            if ($reread === null) {
                return;
            }
            $row = $reread;
        }

        $open = in_array($row->status, SystemViews::OPEN_FAMILY, true);
        $activityMicros = ViewZsets::toMicros((string) $row->last_activity_at);

        // my_open — the old assignee's set first (a reassignment must REMOVE).
        $oldAssignee = $before->assignee_id ?? null;
        if ($oldAssignee !== null && $oldAssignee !== $row->assignee_id) {
            $this->syncOut(SystemViews::userView('my_open', $oldAssignee), $ticketId, $row);
        }
        if ($row->assignee_id !== null) {
            $view = SystemViews::userView('my_open', $row->assignee_id);
            $open
                ? $this->syncIn($view, $ticketId, $activityMicros, $row)
                : $this->syncOut($view, $ticketId, $row);
        }

        // unassigned — first-come: score is the TICKET's birth stamp (BR-04).
        ($open && $row->assignee_id === null)
            ? $this->syncIn('unassigned', $ticketId, ViewZsets::toMicros((string) $row->ticket_created_at), $row)
            : $this->syncOut('unassigned', $ticketId, $row);

        // sla_at_risk — seam columns (fixture-fed until Doc 12; Amendment rider (ii)).
        ($open && in_array($row->sla_state, ['warned', 'breached'], true) && $row->sla_due_at !== null)
            ? $this->syncIn('sla_at_risk', $ticketId, ViewZsets::toMicros((string) $row->sla_due_at), $row)
            : $this->syncOut('sla_at_risk', $ticketId, $row);

        // expiring_windows — Doc 05 FR-22's closing/expired with open tickets.
        /** @var string|null $windowStateRaw */
        $windowStateRaw = DB::table('conversations')->where('id', $row->conversation_id)->value('reply_window_state');
        $windowState = $windowStateRaw ?? '';
        ($open && in_array($windowState, ['closing', 'expired'], true) && $row->window_expires_at !== null)
            ? $this->syncIn('expiring_windows', $ticketId, ViewZsets::toMicros((string) $row->window_expires_at), $row)
            : $this->syncOut('expiring_windows', $ticketId, $row);

        // rescue — channel_unreachable OR a live rescue flag (P-C2, S11 step 9: the SAME predicate as
        // SystemViews::directQuery('rescue'); SystemViewMembershipTest holds the two forms equal), any status.
        $rescued = (bool) $row->channel_unreachable || DB::table('rescue_flags')->where('ticket_id', $ticketId)->whereNull('cleared_at')->exists();
        $rescued
            ? $this->syncIn('rescue', $ticketId, $activityMicros, $row)
            : $this->syncOut('rescue', $ticketId, $row);

        // ── A-30 variants of the shared views: every MATERIALIZED signature
        //    is patched with the same membership decision ∩ its scope
        //    predicate (lazy sets that were never built get nothing — they
        //    build correct on first read).
        $sharedMemberships = [
            'unassigned' => [$open && $row->assignee_id === null, ViewZsets::toMicros((string) $row->ticket_created_at)],
            'sla_at_risk' => [$open && in_array($row->sla_state, ['warned', 'breached'], true) && $row->sla_due_at !== null, $row->sla_due_at !== null ? ViewZsets::toMicros((string) $row->sla_due_at) : 0],
            'expiring_windows' => [$open && in_array($windowState, ['closing', 'expired'], true) && $row->window_expires_at !== null, $row->window_expires_at !== null ? ViewZsets::toMicros((string) $row->window_expires_at) : 0],
            'rescue' => [$rescued, $activityMicros],
        ];
        foreach ($sharedMemberships as $view => [$inView, $score]) {
            foreach ($this->variants->signatures($view) as $signature) {
                $variantKey = $view.':scope:'.$signature;
                ($inView && ViewVariants::signatureMatches($signature, $row))
                    ? $this->syncIn($variantKey, $ticketId, $score, $row)
                    : $this->syncOut($variantKey, $ticketId, $row);
            }
        }

        // ── Materialized saved views (T-01's incremental patch) + their variants.
        foreach ($this->savedViews->materializedIds() as $savedId) {
            /** @var string|null $filtersJson */
            $filtersJson = DB::table('inbox_saved_views')->where('id', $savedId)->whereNull('deleted_at')->value('filters');
            if ($filtersJson === null) {
                continue; // deleted definition — de-materialization races are benign
            }
            /** @var array<string, mixed> $filters */
            $filters = json_decode($filtersJson, true, 16, JSON_THROW_ON_ERROR);

            $inView = SavedViewFilters::matches($filters, $row);
            $savedKey = 'saved:'.$savedId;
            $inView
                ? $this->syncIn($savedKey, $ticketId, $activityMicros, $row)
                : $this->syncOut($savedKey, $ticketId, $row);

            foreach ($this->variants->signatures($savedKey) as $signature) {
                $variantKey = $savedKey.':scope:'.$signature;
                ($inView && ViewVariants::signatureMatches($signature, $row))
                    ? $this->syncIn($variantKey, $ticketId, $activityMicros, $row)
                    : $this->syncOut($variantKey, $ticketId, $row);
            }
        }

        // following — membership from truth; activity rescores every follower.
        /** @var list<string> $followers */
        $followers = DB::table('ticket_followers')->where('ticket_id', $ticketId)->pluck('user_id')->all();
        foreach ($followers as $followerId) {
            $this->syncIn(SystemViews::userView('following', $followerId), $ticketId, $activityMicros, $row);
        }
        // A follower REMOVAL is synced when its event names the user (below);
        // recompute alone cannot know who left, and scanning every user's set
        // would be the stampede T-01 forbids.
    }

    /**
     * Doc 05 EC-04's group truth, recomputed from the customer's OWN list
     * rows: "one customer, two conversations … inbox groups by customer with
     * a dual-channel badge; agents are warned when replying in the
     * older-activity conversation." Open-family rows only carry the badge
     * (EC-04's "if both have open tickets"); the older flag rides every
     * badged row whose conversation is not the freshest. Returns the SIBLING
     * ticket ids whose flags changed (the caller re-syncs their views).
     *
     * The flags belong to the whole group, so the customer has a lock of its own, always
     * taken AFTER a ticket's and never the other way round. One ticket alone needs none.
     *
     * @param  ListItemRow  $row
     * @return list<string>
     */
    private function recomputeCustomerGroup(object $row): array
    {
        $customerId = $row->customer_id;
        if ($customerId === null || (! $row->dual_channel && ! $row->older_channel_activity
            && DB::table('ticket_list_items')->where('customer_id', $customerId)->where('ticket_id', '!=', $row->ticket_id)->doesntExist())) {
            return [];
        }

        return ListLock::hold(self::CUSTOMER_LOCK, $customerId, fn (): array => $this->writeGroupFlags($row));
    }

    /**
     * @param  ListItemRow  $row
     * @return list<string>
     */
    private function writeGroupFlags(object $row): array
    {
        /** @var list<object{ticket_id: string, conversation_id: string, status: string, last_activity_at: string|null, dual_channel: bool, older_channel_activity: bool}> $group */
        $group = DB::table('ticket_list_items')
            ->where('customer_id', $row->customer_id)
            ->get(['ticket_id', 'conversation_id', 'status', 'last_activity_at', 'dual_channel', 'older_channel_activity'])
            ->all();

        $openRows = array_values(array_filter($group, fn (object $item): bool => in_array($item->status, SystemViews::OPEN_FAMILY, true)));
        $openConversations = array_unique(array_map(fn (object $item): string => $item->conversation_id, $openRows));
        $dual = count($openConversations) >= 2;

        $freshestMicros = 0;
        foreach ($openRows as $item) {
            if ($item->last_activity_at !== null) {
                $freshestMicros = max($freshestMicros, ViewZsets::toMicros($item->last_activity_at));
            }
        }

        $changedSiblings = [];
        foreach ($group as $item) {
            $isOpen = in_array($item->status, SystemViews::OPEN_FAMILY, true);
            $wantDual = $dual && $isOpen;
            $wantOlder = $wantDual
                && $item->last_activity_at !== null
                && ViewZsets::toMicros($item->last_activity_at) < $freshestMicros;

            if ((bool) $item->dual_channel === $wantDual && (bool) $item->older_channel_activity === $wantOlder) {
                continue;
            }

            DB::table('ticket_list_items')->where('ticket_id', $item->ticket_id)->update([
                'dual_channel' => $wantDual,
                'older_channel_activity' => $wantOlder,
                'updated_at' => DB::raw(TicketListItems::NEXT_AGE),
            ]);

            if ($item->ticket_id !== $row->ticket_id) {
                $changedSiblings[] = $item->ticket_id;
            }
        }

        return $changedSiblings;
    }

    /**
     * Membership add/rescore + the T-02 delta + the T-03 count, in one place.
     *
     * @param  ListItemRow  $row
     */
    private function syncIn(string $viewKey, string $ticketId, int $scoreMicros, object $row): void
    {
        $isNew = $this->zsets->add($viewKey, $ticketId, $scoreMicros);

        $this->pusher->toViewKey($viewKey, 'inbox.view_delta', [
            'type' => 'view_delta',
            'view_key' => $viewKey,
            'op' => $isNew ? 'add' : 'patch',
            'id' => $ticketId,
            'sort_key' => $scoreMicros,
            // Assembled in the context-free file (the status-writer gate's
            // design constraint — see TicketListItems::patchFor).
            'patch' => TicketListItems::patchFor($row),
        ]);
        $this->counts->onDelta($viewKey);
    }

    /** @param  ListItemRow|null  $row  what the ticket is now: only its age is told (see TicketListItems::NEXT_AGE) */
    private function syncOut(string $viewKey, string $ticketId, ?object $row = null): void
    {
        if (! $this->zsets->remove($viewKey, $ticketId)) {
            return; // was never a member — no delta, no count churn (T-02 precision)
        }

        $this->pusher->toViewKey($viewKey, 'inbox.view_delta', [
            'type' => 'view_delta',
            'view_key' => $viewKey,
            'op' => 'remove',
            'id' => $ticketId,
        ] + ($row === null ? [] : ['patch' => ['updated_at' => $row->updated_at]]));
        $this->counts->onDelta($viewKey);
    }

    /**
     * FR-26's non-mention bell rows. Q7's posture holds row-level too: the
     * payload carries IDENTIFIERS ONLY (event_id, enum statuses, counts) —
     * never reason text or message content. Actors never notify themselves.
     *
     * @param  array<string, mixed>  $payload
     */
    private function mintBellRows(string $eventId, string $name, array $payload): void
    {
        $rows = match ($name) {
            // Assignment → the NEW assignee (a null new_assignee_id IS the
            // unassign — nobody's bell rings for a queue return).
            'ticket.assigned' => ($to = self::strOr($payload, 'new_assignee_id')) !== '' && $to !== self::strOr($payload, 'by') && $this->stillHolds($eventId, $payload, $to)
                ? [[$to, 'notify.inbox.assignment', self::str($payload, 'ticket_id'), []]]
                : [],
            // Escalation-to-ME (the named target) + Doc 06 FR-18's follower
            // notice, minus the actor and the target (no double row).
            'ticket.escalated' => array_merge(
                ($to = self::strOr($payload, 'target_id')) !== '' && $to !== self::strOr($payload, 'actor_id')
                    ? [[$to, 'notify.inbox.escalation', self::str($payload, 'ticket_id'), []]]
                    : [],
                array_map(
                    fn (string $userId): array => [$userId, 'notify.inbox.follower', self::str($payload, 'ticket_id'), ['kind' => 'escalation']],
                    $this->followersExcept(self::str($payload, 'ticket_id'), [self::strOr($payload, 'actor_id'), self::strOr($payload, 'target_id')]),
                ),
            ),
            // Doc 06 FR-18: followers hear status changes.
            'ticket.status_changed' => array_map(
                fn (string $userId): array => [$userId, 'notify.inbox.follower', self::str($payload, 'ticket_id'), [
                    'kind' => 'status', 'old_status' => self::str($payload, 'old_status'), 'new_status' => self::str($payload, 'new_status'),
                ]],
                $this->followersExcept(self::str($payload, 'ticket_id'), [self::strOr($payload, 'actor_id')]),
            ),
            // Doc 06 FR-18: followers hear public replies (never notes —
            // those are the mention row's channel). The author never
            // self-notifies.
            'message.sent' => $this->publicReplyRows($payload),
            // A reply did not go out → the person who wrote it (ruling 2026-12-29, extending FR-26). Not when
            // it was already sent again, and not to an account that is switched off.
            'message.failed' => ($f = $this->failedReplyOf($payload)) !== null && $f['bell_to'] !== null
                ? [[$f['bell_to'], 'notify.inbox.reply_failed', $f['ticket_id'], []]]
                : [],
            // Window closing → the open ticket's assignee (Doc 05 FR-22: an OPTIONAL notification, and
            // telegram.window.closing_notify is the option; the per-category opt-in layer is Doc 16's surface).
            'telegram.window.closing' => app(\App\Support\Settings\SettingsRepository::class)->get('telegram.window.closing_notify') !== false
                && ($t = $this->windowClosingTarget($payload)) !== null && $this->stillCloses($eventId, $payload, $t['ticket_id'])
                ? [[$t['user_id'], 'notify.inbox.window_closing', $t['ticket_id'], ['expires_at' => self::strOr($payload, 'expires_at')]]]
                : [],
            // Doc 05 FR-09/SEC-04: a support account stopped working → the people who manage bots.
            'telegram.connection.notified' => $this->connectionBellRows($payload),
            // Bulk finished → the requester, with the summary COUNTS only.
            'ticket.bulk_completed' => ($to = self::strOr($payload, 'requested_by')) !== ''
                ? [[$to, 'notify.inbox.bulk_completed', null, [
                    'ok' => is_int($payload['ok'] ?? null) ? $payload['ok'] : 0,
                    'failed' => is_array($payload['failed'] ?? null) ? count($payload['failed']) : 0,
                ]]]
                : [],
            // ── S09 packet 2 (countersigned): Doc 09's notification categories.
            //    Kill-switch flip → every live ai.killswitch holder EXCEPT the
            //    actor (SEC-05's in-app mirror of the audit entry); identifiers
            //    + the closed scope axes only.
            'ai.killswitch.changed' => array_map(
                fn (string $userId): array => [$userId, 'notify.ai.killswitch_changed', null, [
                    'surface' => self::strOr($payload, 'surface'), 'channel' => self::strOr($payload, 'channel'),
                    'endpoint_ref' => self::strOr($payload, 'endpoint_ref'), 'is_off' => (bool) ($payload['is_off'] ?? false),
                ]],
                $this->holdersOf('ai.killswitch', [self::strOr($payload, 'actor_id')]),
            ),
            // Anomaly alert → every live reports.supervisor.live holder who may read it
            // (Doc 08 BR-03); the numbers stay on the decision row (decision_id).
            'ai.anomaly.detected' => array_map(
                fn (string $userId): array => [$userId, 'notify.ai.anomaly', null, [
                    'decision_id' => self::strOr($payload, 'decision_id'), 'kind' => self::strOr($payload, 'kind'), 'intent' => self::strOr($payload, 'intent'),
                    // Kept for the reading (DecisionLogScope::bell): the key can be taken away later.
                    ...(self::strOr($payload, 'readers') === 'with_rg_key' ? ['readers' => 'with_rg_key'] : []),
                ]],
                $this->anomalyReaders($payload),
            ),
            // Digest → its ONE recipient, and only if they still hold the key.
            'ai.digest.ready' => ($to = self::strOr($payload, 'recipient_id')) !== '' && in_array($to, $this->holdersOf('reports.supervisor.live', []), true)
                ? [[$to, 'notify.ai.digest', null, ['decision_id' => self::strOr($payload, 'decision_id')]]]
                : [],
            // ── S10 step 7b packet P4 (countersigned; the A-44 amendment's three kb events):
            //    the S09 packet-2 shape — exact recipients, never the actor, identifiers only.
            'kb.variant.submitted' => array_map(
                fn (string $userId): array => [$userId, 'notify.kb.review_requested', null, [
                    'article_id' => self::strOr($payload, 'article_id'), 'variant_id' => self::strOr($payload, 'variant_id'),
                ]],
                $this->holdersOf('kb.articles.publish', [self::strOr($payload, 'actor_id')]),
            ),
            'kb.variant.changes_requested' => ($to = $this->kbSubmitterOf(self::strOr($payload, 'variant_id'), self::strOr($payload, 'actor_id'))) !== null
                ? [[$to, 'notify.kb.changes_requested', null, [
                    'article_id' => self::strOr($payload, 'article_id'), 'variant_id' => self::strOr($payload, 'variant_id'), 'comment_id' => self::strOr($payload, 'comment_id'),
                ]]]
                : [],
            'kb.lock.taken_over' => ($to = self::strOr($payload, 'previous_holder_id')) !== '' && $to !== self::strOr($payload, 'new_holder_id')
                ? [[$to, 'notify.kb.lock_taken_over', null, ['variant_id' => self::strOr($payload, 'variant_id')]]]
                : [],
            // ai.provider.health_changed is DELIBERATELY not an arm: Doc 07's
            // health banner reads it live; a bell row per flap would be noise.
            default => [],
        };

        foreach ($rows as [$userId, $category, $ticketId, $extra]) {
            // Doc 16 T-05: what the person, their role and the company decided is asked in one place.
            $this->gate->tell($category, $userId, $eventId, $extra, $ticketId !== null && $ticketId !== '' ? $ticketId : null, ($c = self::strOr($payload, 'conversation_id')) !== '' ? $c : null);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    private function anomalyReaders(array $payload): array
    {
        $holders = $this->holdersOf('reports.supervisor.live', []);
        $readers = self::strOr($payload, 'readers');
        if ($readers === '') { // an event from before this field
            $readers = self::strOr($payload, 'intent') === 'rg_risk' ? 'with_rg_key' : 'all';
        }
        if ($readers === 'all') {
            return $holders;
        }

        $told = [];
        foreach (\App\Models\User::query()->whereIn('id', $holders)->get() as $user) {
            if ($this->decisions->seesRgSums($user) === ($readers === 'with_rg_key')) {
                $told[] = $user->identifier();
            }
        }

        return $told;
    }

    /**
     * An "assigned to you" that is carried out late rings only while the ticket is still that person's.
     *
     * @param  array<string, mixed>  $payload
     */
    private function stillHolds(string $eventId, array $payload, string $userId): bool
    {
        $ticketId = self::str($payload, 'ticket_id');

        if (DB::table('tickets')->where('id', $ticketId)->where('assignee_id', $userId)->exists()) {
            return true;
        }
        $this->bellOvertaken($eventId, 'ticket.assigned', $ticketId);

        return false;
    }

    /**
     * A "window closes" that is carried out late rings nobody when the customer wrote again since (the window ends
     * later now), or when the window has ended.
     *
     * @param  array<string, mixed>  $payload
     */
    private function stillCloses(string $eventId, array $payload, string $ticketId): bool
    {
        $past = DB::table('conversations')->where('id', self::str($payload, 'conversation_id'))
            ->whereRaw('(reply_window_expires_at > ?::timestamptz OR reply_window_expires_at <= clock_timestamp())', [self::str($payload, 'expires_at')])->exists();

        if (! $past) {
            return true;
        }
        $this->bellOvertaken($eventId, 'telegram.window.closing', $ticketId);

        return false;
    }

    /** The same line as OutboxConsumer::overtaken(). Only the bell stays silent: the list row is read from the rows. */
    private function bellOvertaken(string $eventId, string $event, string $ticketId): void
    {
        Log::info('outbox.event_overtaken', ['event_id' => $eventId, 'event' => $event, 'consumer' => 'ListProjectorConsumer', 'ticket_id' => $ticketId]);
    }

    /** P4: the variant's SUBMITTER (the latest kb.variant.submitted audit actor) — the payload stays the countersigned five keys. */
    private function kbSubmitterOf(string $variantId, string $actorId): ?string
    {
        /** @var object{actor_id: string|null}|null $row */
        $row = DB::table('audit_log')->where('action_key', 'kb.variant.submitted')->where('entity_id', $variantId)->orderByDesc('occurred_at')->orderByDesc('id')->first(['actor_id']);

        return $row === null || ! is_string($row->actor_id) || $row->actor_id === '' || $row->actor_id === $actorId ? null : $row->actor_id;
    }

    /**
     * Live permission holders (active staff whose verdict allows $key),
     * minus $excluded — resolved at projection time through the one verdict
     * door (no cached holder list goes stale on a role change).
     *
     * @param  list<string>  $excluded
     * @return list<string>
     */
    private function holdersOf(string $key, array $excluded): array
    {
        $holders = [];
        foreach (\App\Models\User::query()->whereNull('disabled_at')->get() as $user) {
            $id = $user->identifier();
            if (in_array($id, $excluded, true)) {
                continue;
            }
            if ($this->verdicts->verdictFor($user, $key)->allowed) {
                $holders[] = $id;
            }
        }

        return $holders;
    }

    /**
     * FR-18's public-reply follower rows: agent-authored, NOT internal, on a
     * conversation with an open ticket — else no fanout.
     *
     * @param  array<string, mixed>  $payload
     * @return list<array{0: string, 1: string, 2: string|null, 3: array<string, mixed>}>
     */
    private function publicReplyRows(array $payload): array
    {
        /** @var object{author_type: string, author_id: string|null, is_internal: bool}|null $message */
        $message = DB::table('messages')->where('id', self::str($payload, 'message_id'))
            ->first(['author_type', 'author_id', 'is_internal']);
        if ($message === null || $message->author_type !== 'agent' || $message->is_internal) {
            return [];
        }
        $ticketId = $this->ticketForConversation(self::strOr($payload, 'conversation_id'));
        if ($ticketId === null) {
            return [];
        }

        return array_map(
            fn (string $userId): array => [$userId, 'notify.inbox.follower', $ticketId, ['kind' => 'reply']],
            $this->followersExcept($ticketId, [is_string($message->author_id) ? $message->author_id : '']),
        );
    }

    /**
     * The staff reply a message.failed names, while it is still failed, with its ticket.
     *
     * @param  array<string, mixed>  $payload
     * @return array{ticket_id: string, bell_to: string|null}|null
     */
    private function failedReplyOf(array $payload): ?array
    {
        /** @var object{author_id: string|null, conversation_id: string, created_at: string}|null $reply */
        $reply = DB::table('messages')->where('id', self::str($payload, 'message_id'))
            ->where('direction', 'out')->where('author_type', 'agent')->where('is_internal', false)
            ->where('delivery_state', 'failed_final')
            ->first(['author_id', 'conversation_id', 'created_at']);
        $ticketId = $reply === null ? null : $this->failedReplies->ticketOf($reply->conversation_id, $reply->created_at);
        if ($reply === null || $ticketId === null) {
            return null;
        }
        $active = $reply->author_id !== null && DB::table('users')->where('id', $reply->author_id)->whereNull('disabled_at')->exists();

        return ['ticket_id' => $ticketId, 'bell_to' => $active ? $reply->author_id : null];
    }

    /**
     * @param  list<string>  $excluded
     * @return list<string>
     */
    private function followersExcept(string $ticketId, array $excluded): array
    {
        if ($ticketId === '') {
            return [];
        }
        /** @var list<string> $followers */
        $followers = DB::table('ticket_followers')->where('ticket_id', $ticketId)->pluck('user_id')->all();

        return array_values(array_diff($followers, array_filter($excluded)));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{user_id: string, ticket_id: string}|null
     */
    private function windowClosingTarget(array $payload): ?array
    {
        $ticketId = $this->ticketForConversation(self::strOr($payload, 'conversation_id'));
        if ($ticketId === null) {
            return null;
        }
        /** @var string|null $assignee */
        $assignee = DB::table('tickets')->where('id', $ticketId)->value('assignee_id');

        return is_string($assignee) && $assignee !== '' ? ['user_id' => $assignee, 'ticket_id' => $ticketId] : null;
    }

    /**
     * Doc 05's three categories. FS-04: a connection that keeps switching rings once an hour as
     * "unstable" — every later digest event of that hour adds nothing.
     *
     * @param  array<string, mixed>  $payload
     * @return list<array{0: string, 1: string, 2: string|null, 3: array<string, mixed>}>
     */
    private function connectionBellRows(array $payload): array
    {
        $connectionId = self::strOr($payload, 'connection_id');
        $state = self::strOr($payload, 'state');
        // SEC-04: "paused" and "disconnected" are news only about an account that was ours. One that
        // nobody accepted rings as "waiting" after ten minutes, and not at all once it is gone.
        if ($state !== 'pending' && ! app(\App\Domain\Telegram\Connections\ConnectionAlerts::class)->everAccepted($connectionId)) {
            return [];
        }
        $category = match (true) {
            self::strOr($payload, 'delivery') === 'digest' => 'notify.telegram.connection_flap_digest',
            $state === 'pending' => 'notify.telegram.connection_pending',
            default => 'notify.telegram.connection_state',
        };

        if ($category === 'notify.telegram.connection_flap_digest' && DB::table('inbox_notifications')
            ->where('category', $category)
            ->whereRaw("payload->>'connection_id' = ?", [$connectionId])
            ->whereRaw("created_at > clock_timestamp() - interval '1 hour'")
            ->exists()) {
            return [];
        }

        return array_map(
            static fn (string $userId): array => [$userId, $category, null, ['connection_id' => $connectionId, 'state' => $state]],
            $this->holdersOf('telegram.bots.manage', []),
        );
    }

    /** @param array<string, mixed> $payload */
    private function applyMention(string $eventId, array $payload): void
    {
        $ticketId = $this->ticketForConversation(self::str($payload, 'conversation_id'));
        if ($ticketId === null) {
            return; // a mention in a conversation with no ticket has no list row to join
        }

        // C-09 as physics: the event-dedupe index makes the second delivery a no-op. The gate always stores this row,
        // because the view "mentions" is made of it; whether the bell shows it is the person's choice (Doc 16 FR-09).
        $this->gate->tell('notify.inbox.mention', self::str($payload, 'mentioned_user_id'), $eventId, [], $ticketId, self::str($payload, 'conversation_id'));

        /** @var object{created_at: string}|null $rowStamp */
        $rowStamp = DB::table('inbox_notifications')
            ->where('user_id', self::str($payload, 'mentioned_user_id'))
            ->whereRaw("payload->>'event_id' = ?", [$eventId])
            ->select('created_at')->first();

        if ($rowStamp !== null) {
            $view = SystemViews::userView('mentions', self::str($payload, 'mentioned_user_id'));
            $isNew = $this->zsets->add($view, $ticketId, ViewZsets::toMicros($rowStamp->created_at));
            $this->pusher->toViewKey($view, 'inbox.view_delta', [
                'type' => 'view_delta',
                'view_key' => $view,
                'op' => $isNew ? 'add' : 'patch',
                'id' => $ticketId,
                'sort_key' => ViewZsets::toMicros($rowStamp->created_at),
            ]);
            $this->counts->onDelta($view);
        }
    }

    /**
     * A-32's resolution door (thread open / bell dismiss — steps 9/12 call it):
     * latch read_at on the user's unresolved mention rows for the ticket and
     * drop the membership when none remain.
     */
    public function markMentionsResolved(string $userId, string $ticketId): void
    {
        DB::table('inbox_notifications')
            ->where('user_id', $userId)
            ->where('ticket_id', $ticketId)
            ->where('category', 'notify.inbox.mention')
            ->whereNull('read_at')
            ->update(['read_at' => DB::raw('clock_timestamp()')]);

        $this->syncOut(SystemViews::userView('mentions', $userId), $ticketId);
    }

    /**
     * R-22 (step 14): converge the projection's tags column from ticket truth
     * in ONE set-based statement — the T-07 historical rewrite touches rows by
     * the hundred thousand, so per-row recompute is the wrong tool. The
     * projection is never the source of truth (C-07); this is it catching up.
     *
     * @return int rows converged
     */
    public function syncTagsFromTruth(): int
    {
        return DB::update(
            <<<'SQL'
                UPDATE ticket_list_items li
                   SET tags = to_jsonb(t.tags)
                  FROM tickets t
                 WHERE li.ticket_id = t.id
                   AND li.tags IS DISTINCT FROM to_jsonb(t.tags)
                SQL,
        );
    }

    /**
     * Which tickets an event names — ids only; every VALUE comes from truth.
     *
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    private function affectedTicketIds(string $name, array $payload): array
    {
        // Follower removal must sync the named user's set (recompute cannot
        // know who left). Under the ticket's lock: a worker that read the
        // followers earlier has written its lists by then.
        if ($name === 'ticket.follower_removed') {
            $left = self::str($payload, 'ticket_id');
            ListLock::hold(self::TICKET_LOCK, $left, fn () => $this->syncOut(SystemViews::userView('following', self::str($payload, 'user_id')), $left));
        }

        // S08 escalation #3 part 2 (T-03/EC-01): a CUSTOMER merge re-pointed
        // tickets to the survivor — every list row still carrying the MERGED
        // customer id recomputes from truth (the survivor row), so open list
        // rows never show a tombstone's name.
        if ($name === 'customer.merged') {
            /** @var list<string> $stale */
            $stale = DB::table('ticket_list_items')
                ->where('customer_id', self::str($payload, 'merged_id'))
                ->pluck('ticket_id')->all();

            return $stale;
        }

        // Doc 08 FR-01: the row carries the customer's NAME, so the events that
        // change a name (or whose name it is) recompute that customer's rows.
        $renamed = match ($name) {
            'customer.updated' => in_array('display_name', (array) ($payload['changed'] ?? []), true) ? 'customer_id' : null,
            'customer.identity.unlinked' => 'customer_id',
            'customer.unmerged' => 'survivor_id',
            default => null,
        };
        if (str_starts_with($name, 'customer.')) {
            /** @var list<string> $rows */
            $rows = $renamed === null ? [] : DB::table('ticket_list_items')
                ->where('customer_id', self::str($payload, $renamed))
                ->pluck('ticket_id')->all();

            return $rows;
        }

        return array_values(array_filter(match ($name) {
            'ticket.merged', 'ticket.unmerged' => [self::str($payload, 'source_ticket_id'), self::str($payload, 'target_ticket_id')],
            'ticket.split' => [self::str($payload, 'origin_ticket_id'), self::str($payload, 'new_ticket_id')],
            'message.received', 'message.sent',
            'telegram.window.closing', 'telegram.window.expired', 'telegram.window.reopened' => [$this->ticketForConversation(self::str($payload, 'conversation_id'))],
            default => [isset($payload['ticket_id']) ? self::str($payload, 'ticket_id') : null],
        }));
    }

    private function ticketForConversation(string $conversationId): ?string
    {
        /** @var string|null $id */
        $id = DB::table('conversations')->where('id', $conversationId)->value('open_ticket_id');
        if ($id !== null) {
            return $id;
        }

        /** @var string|null $latest */
        $latest = DB::table('tickets')->where('conversation_id', $conversationId)
            ->orderByDesc('created_at')->orderByDesc('id')->value('id');

        return $latest;
    }

    /**
     * A required string payload key (closed catalog payloads make absence a defect).
     *
     * @param  array<string, mixed>  $payload
     */
    /**
     * A nullable-tolerant read for fanout keys the catalog allows to be null.
     *
     * @param  array<string, mixed>  $payload
     */
    private static function strOr(array $payload, string $key): string
    {
        $value = $payload[$key] ?? null;

        return is_string($value) ? $value : '';
    }

    /** @param array<string, mixed> $payload */
    private static function str(array $payload, string $key): string
    {
        $value = $payload[$key] ?? null;
        if (! is_string($value) || $value === '') {
            throw new \InvalidArgumentException("event payload key {$key} is not a non-empty string");
        }

        return $value;
    }

    /**
     * Tickets whose conversations ride the connection a revoke/active names —
     * bounded by the connection's own conversation set, read from truth.
     *
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    private function rescueAffectedTickets(array $payload): array
    {
        // The event carries Telegram's connection id string (FR-09's payload);
        // conversations.business_connection_id stores the same value — the
        // ChannelUnreachableWriter's own join, reused.
        $connectionId = isset($payload['connection_id']) && is_string($payload['connection_id']) ? $payload['connection_id'] : null;

        $query = DB::table('tickets as t')->join('conversations as c', 'c.id', '=', 't.conversation_id');

        if ($connectionId !== null) {
            $query->where('c.business_connection_id', $connectionId);
        } else {
            // No connection id in the payload: fall back to every flagged ticket
            // plus every rescue member (so recoveries clear) — still bounded.
            /** @var list<string> $flagged */
            $flagged = DB::table('tickets')->where('channel_unreachable', true)->pluck('id')->all();
            $members = $this->zsets->allIds('rescue');

            return array_values(array_unique(array_merge($flagged, $members)));
        }

        /** @var list<string> $ids */
        $ids = $query->pluck('t.id')->all();

        return $ids;
    }
}
