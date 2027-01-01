<?php

declare(strict_types=1);

namespace App\Support\Events;

use App\Jobs\Customers\RollupConsumer;
use App\Jobs\Inbox\ConversationSignalConsumer;
use App\Jobs\Inbox\ListProjectorConsumer;
use App\Jobs\Notifications\NotifyConsumer;
use App\Jobs\OutboxConsumer;
use App\Jobs\Reports\ReportTouchConsumer;
use App\Jobs\Tickets\TicketReopenConsumer;

/**
 * ADR 0011's dispatch map: event name → the DURABLE consumers the outbox relay
 * queues after a row is relayed.
 *
 * THIS IS A REGISTRY IN THE ADR's SENSE: adding a consumer is an entry here —
 * reviewed like any other registry change — never an edit to relay logic. The relay
 * reads the map and knows nothing about what any consumer does.
 *
 * THE CONSUMER CONTRACT. Every class listed here:
 *   - is a queued job constructed as `new Consumer($eventId)` — the event id is the
 *     ONLY payload, because consumers re-read the event row (and re-fetch anything
 *     it identifies) under their own tenant context, so nothing stale or private
 *     rides the queue (SEC-07's posture);
 *   - uses TenantAware: the relay stamps tenantId + correlationId from the outbox
 *     row (C-14 — the correlation survives the relay hop into the consumer);
 *   - is IDEMPOTENT ON event_id (C-09): the relay is at-least-once, the queue is
 *     at-least-once, and a re-driven dead-letter is the recovery path FS-02 promises.
 *
 * Inline EPHEMERAL consumers (Doc 04's RealtimePusher) are a different, legitimate
 * species and do not belong here — the ADR draws exactly that line.
 */
final class ConsumerRegistry
{
    /** @var array<string, list<class-string<OutboxConsumer>>> */
    private const MAP = [
        // Doc 17 FR-05: high-visibility audit entries reach the security feed (Doc 18's reader).
        'audit.high_visibility_recorded' => [\App\Jobs\Audit\SecurityFeed::class],

        // Doc 06 FR-08 / EC-01 / ADR 0011's first entry: a customer message may
        // reopen its ticket, cancel an auto-close, or open a windowed successor.
        // Doc 07 T-01 (S07 step 2): the same event also feeds the list projector
        // (last activity, snippet, unread anchor).
        // Doc 08 FR-03 (S08 step 3): RollupConsumer joins the fan-out —
        //    an event names WHICH customer to recompute; values from truth
        //    (C-09 by construction; contract fixture doc08-events.json).
        // Doc 09 FR-06/FR-10-step-6 (S09 step 6): ClassifyInboundMessage —
        //    the AI turn decision consumes the EVENT as a subscriber
        //    (Doc 04's fan-out contract; batch-tail debounced; idempotent on
        //    the message's existing classify decision). The ReopenConsumerDrillTest
        //    pin moves in THIS commit (the routine line).
        // Doc 05 FR-25/FR-27 (ADR 0082): BotTurnConsumer answers what the bot's self-service took.
        'message.received' => [TicketReopenConsumer::class, \App\Jobs\Telegram\WindowReopenConsumer::class, ListProjectorConsumer::class, RollupConsumer::class, \App\Jobs\Ai\ClassifyInboundMessage::class, \App\Jobs\Automation\AutomationEventConsumer::class, \App\Jobs\Sla\SlaLifecycleConsumer::class, \App\Jobs\Webchat\PreChatConsumer::class, \App\Jobs\Telegram\BotTurnConsumer::class],
        // Doc 05 FR-25 (ADR 0082): the customer asked for a person — one ticket, one answer.
        'telegram.handoff_requested' => [\App\Jobs\Telegram\HandoffRequestedConsumer::class],

        // Doc 09 FR-05 (S09 step 6): the T-05 media hooks' subscribers —
        //    transcript/OCR write-back through the Doc 04 repository door;
        //    FS-03 leaves items untouched on provider outage.
        'media.needs_transcript' => [\App\Jobs\Ai\TranscribeVoiceConsumer::class],
        'media.needs_ocr' => [\App\Jobs\Ai\OcrReceiptConsumer::class],

        // ── Doc 07 T-01 (S07 step 2): the list-projector's durable
        //    subscriptions — 29 events total, each a TRIGGER naming which
        //    tickets to recompute from truth (values never come from
        //    payloads). C-09 proof + kill/re-drive drill: ListProjectorTest;
        //    replay-counting proof: ReplayCountingTest; the doc07.json
        //    consumer-contract fixture was tightened in this same commit.
        // S09 packet 2 (countersigned): Doc 09's notification categories reach the bell
        // through Doc 07's projector — kill-switch flips, anomaly alerts, digests.
        // ai.provider.health_changed is DELIBERATELY NOT projected (Doc 07's banner reads it).
        // S10 step 7b packet P4: the three kb notification arms (the A-44 amendment's events).
        'kb.variant.submitted' => [ListProjectorConsumer::class],
        'kb.variant.changes_requested' => [ListProjectorConsumer::class],
        'kb.lock.taken_over' => [ListProjectorConsumer::class],
        'ai.killswitch.changed' => [ListProjectorConsumer::class],
        'ai.anomaly.detected' => [ListProjectorConsumer::class],
        'ai.digest.ready' => [ListProjectorConsumer::class],
        'message.sent' => [ListProjectorConsumer::class, \App\Jobs\Sla\SlaLifecycleConsumer::class, ConversationSignalConsumer::class],
        'note.mentioned' => [ListProjectorConsumer::class],
        // Doc 08 T-04 (S08 step 8): CustomerSearchIndexer rides the ticket
        //    events that change a customer's SCOPE arrays (assignee_ids /
        //    department_ids on the customers_index doc) — a reassigned-away
        //    agent keeping a customer in search would be a scope leak. The
        //    customer resolves from the ticket ROW (the RollupConsumer
        //    precedent), never the payload.
        // S09 step 11: Doc 06 FR-03's generation half — GenerateTicketSubject through SubjectWriter::generated() (Doc 06's own door).
        'ticket.created' => [ListProjectorConsumer::class, RollupConsumer::class, \App\Jobs\Customers\CustomerSearchIndexer::class, \App\Jobs\Ai\GenerateTicketSubject::class, \App\Jobs\Routing\TicketCreatedRouter::class, \App\Jobs\Automation\AutomationEventConsumer::class, \App\Jobs\Sla\SlaLifecycleConsumer::class, \App\Jobs\Webchat\PreChatConsumer::class, \App\Jobs\Sms\Consumers\TicketCreatedSms::class, ConversationSignalConsumer::class],
        // Doc 11 (S11 step 5): the five FR-07 trigger routers (TicketCreated/Transferred/Unassigned,
        // AssigneeDeactivated, TicketReopened) join DELIBERATELY — durable, idempotent on event_id.
        // Doc 11 (S11 step 4): AssignmentStatsConsumer joins the four assignment-shaped ticket
        // events DELIBERATELY (FR-05/FR-06 counters, recompute-from-truth; contract fixture
        // fixtures/tickets/consumers/doc11.json tightened in the same commit).
        // Doc 11 (S11 step 6): the AVAILABILITY consumer — the dispatcher's only trigger (T-03, no polling);
        // agent.status_changed's FIRST real consumer (the [D11] seam on Doc 07 FR-28 closes here).
        // S11 step 9 (Doc 11 FR-16a): RescueConsumer arms/disarms the heartbeat-rescue timer.
        // S11 step 9 (Doc 11 FR-16c/EC-06): the orphan path on a deleted queue.
        'org.queue.deleted' => [\App\Jobs\Routing\RescueConsumer::class],
        // P-C2 (S11 step 9): the projector's two rescue arms.
        'rescue.flagged' => [ListProjectorConsumer::class, NotifyConsumer::class],
        'rescue.auto_returned' => [ListProjectorConsumer::class, NotifyConsumer::class],
        'agent.status_changed' => [\App\Jobs\Routing\AvailabilityConsumer::class, \App\Jobs\Routing\RescueConsumer::class],
        'queue.membership_changed' => [\App\Jobs\Routing\AvailabilityConsumer::class],
        // Doc 13 (S13 step 5b, P-QPOS countersigned): the visitor's queue card follows the truth —
        // the waiting set's order moves on placement, assignment and the age-cap boost (bounded fan-out).
        // The queue and the department of the row, and the search's scope keys, follow the placement.
        'ticket.waiting' => [\App\Jobs\Webchat\QueuePositionPush::class, ListProjectorConsumer::class, \App\Jobs\Customers\CustomerSearchIndexer::class],
        'routing.starvation_boosted' => [\App\Jobs\Webchat\QueuePositionPush::class],
        // Doc 13 (S13 step 9b): a scan verdict wakes the visitor's thread — the cursor page is the record.
        'media.stored' => [\App\Jobs\Webchat\MediaStatePush::class, ConversationSignalConsumer::class],
        'media.infected' => [\App\Jobs\Webchat\MediaStatePush::class, ConversationSignalConsumer::class],
        'queue.temporary_grant.created' => [\App\Jobs\Routing\AvailabilityConsumer::class, NotifyConsumer::class],
        'ticket.status_changed' => [ListProjectorConsumer::class, RollupConsumer::class, \App\Jobs\Routing\AssignmentStatsConsumer::class, \App\Jobs\Routing\AvailabilityConsumer::class, \App\Jobs\Automation\AutomationEventConsumer::class, \App\Jobs\Sla\SlaLifecycleConsumer::class, ConversationSignalConsumer::class],
        // ── Doc 10 FR-13/T-04/T-05 (S10 step 6): the index-maintenance consumer of
        //    kb.article.published — chunk → sanitize (the one door) → embed changed
        //    chunks → ONE-statement generation swap → kb.retrieval.updated. Idempotent
        //    on event_id (an already-serving version is a no-op); embeddings down →
        //    throws → retry/re-drive (FS-01). Contract fixture: fixtures/kb/consumers/
        //    doc10-events.json; ticket roster deliberately empty (doc10.json). This is
        //    the [D10] close of Doc 09 FR-10 (BS:57) and T-05 (BS:88).
        'kb.article.published' => [\App\Jobs\Kb\KbIndexMaintenanceConsumer::class, \App\Jobs\Kb\KbTranslationStateConsumer::class, \App\Jobs\Kb\KbSearchIndexer::class],
        // Doc 10 FR-17 (S10 step 10): the staff keyword index (Meilisearch) follows retirement too — the
        // catalog's Doc10/KbSearchIndexer on both; fixture rows in doc10-events.json SAME commit.
        'kb.retrieval.updated' => [\App\Jobs\Kb\KbSearchIndexer::class],
        // Doc 10 FR-04 (S10 step 8; A-45 AS RULED): the catalog's DECLARED tenant.provisioned
        // consumer, implemented — the starter set seeds right after activation (the disclosed
        // millisecond asynchrony). The ReopenConsumerDrillTest empty pin moves in THIS commit.
        // P-FIELDS (S12 batch D, countersigned): the Doc 08 betting trio lands as REAL customer
        //    field definitions at provisioning — the KB seeder shape (fixture doc12.json; the
        //    ReopenConsumerDrillTest + OrganizationSeederTest pins move in THIS commit).
        // Doc 01 FR-05/EC-03: a suspended or archived company's people are signed out.
        'tenant.state_changed' => [\App\Jobs\Auth\SessionInvalidationConsumer::class],
        'tenant.provisioned' => [\App\Jobs\Kb\KnowledgeBaseSeederConsumer::class, \App\Jobs\Fields\CustomerFieldSeederConsumer::class],
        'ticket.assigned' => [ListProjectorConsumer::class, \App\Jobs\Customers\CustomerSearchIndexer::class, \App\Jobs\Routing\AssignmentStatsConsumer::class, \App\Jobs\Routing\TicketUnassignedRouter::class, \App\Jobs\Routing\AvailabilityConsumer::class, \App\Jobs\Webchat\QueuePositionPush::class, \App\Jobs\Sms\Consumers\TicketAssignedSms::class, ConversationSignalConsumer::class],
        'ticket.assignee_deactivated' => [ListProjectorConsumer::class, \App\Jobs\Customers\CustomerSearchIndexer::class, \App\Jobs\Routing\AssignmentStatsConsumer::class, \App\Jobs\Routing\AssigneeDeactivatedRouter::class],
        'ticket.priority_changed' => [ListProjectorConsumer::class, \App\Jobs\Automation\AutomationEventConsumer::class, \App\Jobs\Sla\SlaLifecycleConsumer::class],
        'ticket.subject_changed' => [ListProjectorConsumer::class],
        'ticket.tagged' => [ListProjectorConsumer::class],
        'ticket.untagged' => [ListProjectorConsumer::class],
        'ticket.transferred' => [ListProjectorConsumer::class, \App\Jobs\Customers\CustomerSearchIndexer::class, \App\Jobs\Routing\AssignmentStatsConsumer::class, \App\Jobs\Routing\TicketTransferredRouter::class, \App\Jobs\Automation\AutomationEventConsumer::class, ConversationSignalConsumer::class],
        'ticket.escalated' => [ListProjectorConsumer::class],
        'ticket.deescalated' => [ListProjectorConsumer::class, NotifyConsumer::class],
        'ticket.merged' => [ListProjectorConsumer::class],
        // Doc 08 T-04: an unmerge writes the source ticket's holder back, so the customer's search document follows.
        // A merge changes no holder and no department.
        'ticket.unmerged' => [ListProjectorConsumer::class, \App\Jobs\Customers\CustomerSearchIndexer::class],
        'ticket.split' => [ListProjectorConsumer::class],
        'ticket.spam_marked' => [ListProjectorConsumer::class, RollupConsumer::class],
        'ticket.spam_unmarked' => [ListProjectorConsumer::class, RollupConsumer::class],
        // Doc 09 T-08 (S09 step 9): outcome enrichment joins ticket events to
        //    the AI decisions that created the ticket (ai_decisions.ticket_id);
        //    contract fixture fixtures/tickets/consumers/doc09.json; the
        //    ReopenConsumerDrillTest pin moves in THIS commit.
        'ticket.reopened' => [ListProjectorConsumer::class, \App\Jobs\Ai\AiOutcomeEnrichmentConsumer::class, \App\Jobs\Routing\TicketReopenedRouter::class, \App\Jobs\Routing\RescueConsumer::class, NotifyConsumer::class],   // S11 step 9: EC-08 courtesy hold
        'ticket.resolved' => [ListProjectorConsumer::class, \App\Jobs\Ai\AiOutcomeEnrichmentConsumer::class, \App\Jobs\Csat\CsatArmConsumer::class, \App\Jobs\Sms\Consumers\TicketResolvedSms::class],
        'ai.resolved' => [\App\Jobs\Csat\CsatArmConsumer::class],
        'ticket.closed' => [ListProjectorConsumer::class, \App\Jobs\Sms\Consumers\TicketClosedSms::class],
        'ticket.follower_added' => [ListProjectorConsumer::class, NotifyConsumer::class],
        'ticket.follower_removed' => [ListProjectorConsumer::class],
        'telegram.window.closing' => [ListProjectorConsumer::class, \App\Jobs\Automation\AutomationEventConsumer::class],
        'telegram.window.expired' => [ListProjectorConsumer::class, \App\Jobs\Automation\AutomationEventConsumer::class, \App\Jobs\Sla\SlaLifecycleConsumer::class],
        // ── Doc 12 FR-01/FR-04 (S12 step 4, ADR 0011): AutomationEventConsumer joins
        //    the eight EXISTING trigger events DELIBERATELY (the FR-01 vocabulary;
        //    sla.*/csat.received/form.submitted join at their landing steps WITH their
        //    events). Idempotent on event_id by the executions (rule, event) unique;
        //    read-slices conform to fixtures/tickets/consumers/doc12.json (tightened
        //    this commit); drill: AutomationConsumerDrillTest, same commit.
        'customer.rg_flag.set' => [\App\Jobs\Automation\AutomationEventConsumer::class, \App\Jobs\Sms\Consumers\RgFlagSmsSuppression::class],

        // ── Doc 14 (S14 step 6; CONSUMER AMENDMENT 1 as filed — ADR 0011, A-45):
        //    the declared SMS consumers, each through the ONE EnqueueSms door,
        //    idempotent on event_id by causation; doc14.json tightened in THIS
        //    commit; the ReopenConsumerDrillTest pin moves in THIS commit too.
        'customer.rg_flag.cleared' => [\App\Jobs\Sms\Consumers\RgFlagSmsSuppression::class],
        'customer.suppression.set' => [\App\Jobs\Sms\Consumers\SuppressionSetSms::class],
        'automation.sms.requested' => [\App\Jobs\Sms\Consumers\AutomationSmsRequested::class],
        // ── Doc 12 FR-09/FR-10 (S12 step 6): SlaLifecycleConsumer joins the seven
        //    state events DELIBERATELY (arming, EC-02 re-arm, clears, pauses,
        //    EC-03 retarget, the window-unreachable pause); sla.warned/breached
        //    now EXIST, so the automation trigger consumer joins them too.
        // P-CHIP (S12 batch D, countersigned): the Doc 07 projector joins the two flip events
        //    DELIBERATELY — the row re-reads Chips' truth (fixture doc07-events.json; the
        //    ListProjectorTest event-count pin moves in THIS commit, the routine line).
        'sla.warned' => [\App\Jobs\Automation\AutomationEventConsumer::class, ListProjectorConsumer::class, NotifyConsumer::class],
        'sla.breached' => [\App\Jobs\Automation\AutomationEventConsumer::class, ListProjectorConsumer::class, NotifyConsumer::class],
        'telegram.window.reopened' => [ListProjectorConsumer::class, \App\Jobs\Sla\SlaLifecycleConsumer::class],
        // Doc 12 FR-08: the SLA consumer joins both — a disconnect pauses, the return resumes.
        // It goes first: the list row reads the due time the SLA consumer writes.
        'telegram.connection.revoked' => [\App\Jobs\Sla\SlaLifecycleConsumer::class, ListProjectorConsumer::class],
        'telegram.connection.active' => [\App\Jobs\Sla\SlaLifecycleConsumer::class, ListProjectorConsumer::class],
        // Doc 05 FR-09/SEC-04/FS-04: the bell of the people who manage bots.
        'telegram.connection.notified' => [ListProjectorConsumer::class],

        // Doc 08 FR-22/T-03 (S08 step 3): the customer merge family — the
        //    rollup consumer recomputes survivor (and restored, on unmerge);
        //    Doc 07's projector consumption of customer.merged (T-03's list
        //    rewrite) lands with the merge saga at step 6, escalation #3.
        // Doc 08 T-04 (S08 step 8): the search indexer joins — survivor
        //    reindexed, the tombstoned merged row REMOVED from the index
        //    (BR-05: tombstones redirect, they do not surface as results).
        // S08 escalation #3 part 2 (T-03/EC-01): the Doc 07 projector joins —
        //    the DECLARED consumer finally implemented; list rows carrying the
        //    merged customer recompute from the survivor ROW (truth, never
        //    payload). Routine line applied: doc07-events.json moved same-commit.
        'customer.merged' => [RollupConsumer::class, \App\Jobs\Customers\CustomerSearchIndexer::class, ListProjectorConsumer::class],
        'customer.unmerged' => [RollupConsumer::class, \App\Jobs\Customers\CustomerSearchIndexer::class, ListProjectorConsumer::class],

        // Doc 08 T-04 (S08 step 8): the customers_index feed — the seven
        //    FR-22 events the catalog names Doc08/SearchIndexer on. Documents
        //    are rewritten from TRUTH per delivery (C-09 by construction).
        'customer.created' => [\App\Jobs\Customers\CustomerSearchIndexer::class],
        // Doc 08 FR-01: the catalog declares Doc07/ListProjector on updated, unlinked and
        //    unmerged — the inbox row shows the customer's name and must follow it.
        'customer.updated' => [\App\Jobs\Customers\CustomerSearchIndexer::class, ListProjectorConsumer::class],
        'customer.identity.linked' => [\App\Jobs\Customers\CustomerSearchIndexer::class],
        'customer.identity.unlinked' => [\App\Jobs\Customers\CustomerSearchIndexer::class, ListProjectorConsumer::class],
        'customer.fields_changed' => [\App\Jobs\Customers\CustomerSearchIndexer::class],

        // Doc 08 FR-18/T-06 (S08 step 7): the blocking cascade — quiets every
        //    conversation on block, restores exactly the cascade-blocked set
        //    on unblock (amendment addition 7's memory).
        'customer.blocked' => [\App\Jobs\Customers\BlockingCascadeConsumer::class],
        'customer.unblocked' => [\App\Jobs\Customers\BlockingCascadeConsumer::class],

        // Doc 07 FR-03 (S07 step 3): channel.health.changed v2's FIRST
        // consumer — the header indicator's feed (inherited row 5; A-22's
        // transition-only semantics consumed, never re-derived).
        'channel.health.changed' => [\App\Jobs\Inbox\HealthIndicatorConsumer::class, \App\Jobs\Webchat\ChannelHealthConsumer::class],

        // Doc 04 FR-25 / Doc 07 FR-04: ConversationSignalConsumer tells the staff who have this
        //    conversation open that it changed — ids only, notes included (N-04: staff channel
        //    alone). It also joins message.sent, media.*, ticket.created, status_changed,
        //    assigned and transferred above; message.received is pushed by NormalizeInbound.
        // Doc 07 FR-09/FR-26 (ruling 2026-12-29): the projector joins failed (the author's bell and the row's
        //    mark) and queued (a reply sent again, or a newer one, takes the mark off) and canceled (brings it back).
        'message.queued' => [ConversationSignalConsumer::class, ListProjectorConsumer::class],
        'message.delivered' => [ConversationSignalConsumer::class],
        // Doc 05 FR-21/EC-14: a reply that Telegram refused for a closed window teaches the account's real window.
        'message.failed' => [ConversationSignalConsumer::class, ListProjectorConsumer::class, \App\Jobs\Telegram\WindowCalibrationConsumer::class],
        'message.canceled' => [ConversationSignalConsumer::class, ListProjectorConsumer::class],
        // The projector: the row's last message and the words in search are the present ones (Doc 04 BR-03).
        'message.edited' => [ConversationSignalConsumer::class, ListProjectorConsumer::class],
        'message.deleted' => [ConversationSignalConsumer::class, ListProjectorConsumer::class],
        'note.added' => [ConversationSignalConsumer::class],
        // Doc 04 FR-15: the reply that newer ones may pass says so in the open conversation.
        'conversation.lane_skipped' => [ConversationSignalConsumer::class],

        // Doc 16 T-05: the notices no other document delivers. The projector's own bell arms go through the same gate.
        'ticket.escalation_rerouted' => [NotifyConsumer::class],
        'routing.no_skill_match' => [NotifyConsumer::class],
        'automation.notify.requested' => [NotifyConsumer::class],
        'automation.loop_guard.tripped' => [NotifyConsumer::class],
        'automation.webhook.disabled' => [NotifyConsumer::class],
        'sms.gateway.health_changed' => [NotifyConsumer::class],
        'sms.cost.threshold' => [NotifyConsumer::class],
        'sms.broadcast.completed' => [NotifyConsumer::class],
        'sms.broadcast.canceled' => [NotifyConsumer::class],
        'branding.sender_state_changed' => [NotifyConsumer::class],
        'tenant.quota_threshold_reached' => [NotifyConsumer::class],
        'tenant.quota_exceeded' => [NotifyConsumer::class],
    ];

    /** @return list<class-string<OutboxConsumer>> */
    public static function consumersFor(string $eventName): array
    {
        return [...(self::MAP[$eventName] ?? []), ...(in_array($eventName, ReportTouchConsumer::events(), true) ? [ReportTouchConsumer::class] : [])];
    }

    /** @return array<string, list<class-string<OutboxConsumer>>> */
    public static function map(): array
    {
        $map = self::MAP;
        // Doc 15 T-02 (ADR 0065): the reports listen to whatever can change a number, about ninety events. That list is
        // theirs and stands where the facts are made; it joins the map here, last, so that a report never delays a reply.
        foreach (ReportTouchConsumer::events() as $eventName) {
            $map[$eventName][] = ReportTouchConsumer::class;
        }

        return $map;
    }
}
