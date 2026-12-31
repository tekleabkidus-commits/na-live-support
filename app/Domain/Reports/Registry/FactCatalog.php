<?php

declare(strict_types=1);

namespace App\Domain\Reports\Registry;

use InvalidArgumentException;

/**
 * Every thing that is counted, once: where it comes from (for the formula disclosure and the rebuild), whether its values
 * are kept one by one for a median, what a drill-down lists, and the smallest honest grain.
 */
final class FactCatalog
{
    /** @var array<string, array{source: string, events: list<string>, dist?: true, list: string, day?: true}> */
    private const FACTS = [
        // Doc 06 — one ticket
        'ticket.created' => ['source' => 'ticket', 'events' => ['ticket.created'], 'list' => 'ticket'],
        'ticket.handled' => ['source' => 'ticket', 'events' => ['message.sent'], 'list' => 'ticket'],
        'ticket.resolved' => ['source' => 'ticket', 'events' => ['ticket.resolved'], 'list' => 'ticket'],
        'ticket.reopened' => ['source' => 'ticket', 'events' => ['ticket.reopened'], 'list' => 'ticket'],
        'ticket.closed' => ['source' => 'ticket', 'events' => ['ticket.closed'], 'list' => 'ticket'],
        'ticket.escalated' => ['source' => 'ticket', 'events' => ['ticket.escalated'], 'list' => 'ticket'],
        'ticket.merged' => ['source' => 'ticket', 'events' => ['ticket.merged'], 'list' => 'ticket'],
        'ticket.transferred' => ['source' => 'ticket', 'events' => ['ticket.transferred'], 'list' => 'ticket'],
        'ticket.rescued' => ['source' => 'ticket', 'events' => ['rescue.flagged'], 'list' => 'ticket'],
        'ticket.first_reply' => ['source' => 'ticket', 'events' => ['ticket.created', 'message.sent'], 'dist' => true, 'list' => 'ticket'],
        'ticket.first_reply_bh' => ['source' => 'ticket', 'events' => ['ticket.created', 'message.sent'], 'dist' => true, 'list' => 'ticket'],
        'ticket.resolution' => ['source' => 'ticket', 'events' => ['ticket.created', 'ticket.resolved'], 'dist' => true, 'list' => 'ticket'],
        'ticket.resolution_bh' => ['source' => 'ticket', 'events' => ['ticket.created', 'ticket.resolved'], 'dist' => true, 'list' => 'ticket'],
        'ticket.open' => ['source' => 'ticket', 'events' => ['ticket.created', 'ticket.status_changed', 'ticket.assigned', 'ticket.transferred', 'ticket.waiting'], 'list' => 'ticket'],
        'customer.repeat' => ['source' => 'ticket', 'events' => ['ticket.created', 'ticket.resolved', 'ticket.reopened'], 'list' => 'ticket'],
        'macro.used' => ['source' => 'ticket', 'events' => ['macro.used'], 'list' => 'ticket'],
        'automation.ran' => ['source' => 'ticket', 'events' => ['automation.rule.executed'], 'list' => 'ticket'],
        // Doc 11 — its waits
        'queue.in' => ['source' => 'ticket', 'events' => ['ticket.waiting', 'ticket.assigned'], 'list' => 'ticket'],
        'queue.out' => ['source' => 'ticket', 'events' => ['ticket.assigned', 'ticket.waiting', 'ticket.status_changed'], 'list' => 'ticket'],
        'queue.wait' => ['source' => 'ticket', 'events' => ['ticket.waiting', 'ticket.assigned'], 'dist' => true, 'list' => 'ticket'],
        'queue.starved' => ['source' => 'ticket', 'events' => ['routing.starvation_boosted'], 'list' => 'ticket'],
        'queue.no_skill' => ['source' => 'event', 'events' => ['routing.no_skill_match'], 'list' => 'none'],
        // Doc 12 — its SLA stages, and satisfaction
        'sla.met' => ['source' => 'ticket', 'events' => ['sla.instance.armed', 'message.sent', 'ticket.resolved'], 'list' => 'ticket'],
        'sla.breached' => ['source' => 'ticket', 'events' => ['sla.breached'], 'list' => 'ticket'],
        'sla.warned' => ['source' => 'ticket', 'events' => ['sla.warned'], 'list' => 'ticket'],
        'sla.warning_ended' => ['source' => 'ticket', 'events' => ['sla.warned', 'sla.breached', 'message.sent', 'ticket.resolved'], 'list' => 'ticket'],
        'sla.time_to_breach' => ['source' => 'ticket', 'events' => ['sla.breached'], 'dist' => true, 'list' => 'ticket'],
        'sla.paused' => ['source' => 'ticket', 'events' => ['ticket.status_changed', 'telegram.window.expired'], 'list' => 'ticket'],
        'sla.elapsed' => ['source' => 'ticket', 'events' => ['sla.instance.armed', 'sla.breached', 'message.sent', 'ticket.resolved'], 'list' => 'ticket'],
        'sla.held' => ['source' => 'ticket', 'events' => ['ticket.status_changed', 'telegram.window.expired'], 'list' => 'ticket'],
        'csat.sent' => ['source' => 'survey', 'events' => ['csat.sent'], 'list' => 'ticket'],
        'csat.score' => ['source' => 'survey', 'events' => ['csat.received'], 'dist' => true, 'list' => 'ticket'],
        // Doc 04/05 — messages, chats and lines
        'message.in' => ['source' => 'message', 'events' => ['message.received'], 'list' => 'message'],
        'message.out' => ['source' => 'message', 'events' => ['message.queued'], 'list' => 'message'],
        'message.delivered' => ['source' => 'message', 'events' => ['message.sent', 'message.delivered'], 'list' => 'message'],
        'message.failed' => ['source' => 'message', 'events' => ['message.failed'], 'list' => 'message'],
        'message.media' => ['source' => 'message', 'events' => ['message.received', 'media.stored'], 'list' => 'message'],
        'message.response' => ['source' => 'message', 'events' => ['message.received', 'message.sent'], 'dist' => true, 'list' => 'message'],
        'chat.active' => ['source' => 'chat_day', 'events' => ['message.received', 'message.sent'], 'list' => 'conversation', 'day' => true],
        'chat.started' => ['source' => 'chat_day', 'events' => ['message.received'], 'list' => 'conversation'],
        'window.expired' => ['source' => 'event', 'events' => ['telegram.window.expired'], 'list' => 'conversation'],
        'window.calibrated' => ['source' => 'event', 'events' => ['telegram.window.calibrated'], 'list' => 'conversation'],
        'window.invited' => ['source' => 'sms', 'events' => ['sms.sent', 'message.received'], 'list' => 'sms'],
        'bot.blocked' => ['source' => 'event', 'events' => ['telegram.bot_blocked'], 'list' => 'none'],
        'bot.unblocked' => ['source' => 'event', 'events' => ['telegram.bot_unblocked'], 'list' => 'none'],
        'line.known' => ['source' => 'line_day', 'events' => ['telegram.connection.active', 'channel.health.changed'], 'list' => 'none'],
        'line.down' => ['source' => 'line_day', 'events' => ['telegram.connection.paused', 'telegram.connection.revoked', 'channel.health.changed'], 'list' => 'none'],
        // Doc 09 — the AI
        'ai.contact' => ['source' => 'ai_contact', 'events' => ['ai.decision.logged', 'ai.resolved', 'ai.handoff.created'], 'list' => 'conversation'],
        'ai.resolved' => ['source' => 'ai_contact', 'events' => ['ai.resolved'], 'list' => 'conversation'],
        'ai.reopened' => ['source' => 'ai_contact', 'events' => ['ai.resolved', 'ai.decision.logged', 'ticket.created'], 'list' => 'conversation'],
        'ai.handoff' => ['source' => 'ai_contact', 'events' => ['ai.handoff.created'], 'list' => 'conversation'],
        'ai.confidence' => ['source' => 'ai_decision', 'events' => ['ai.decision.logged'], 'list' => 'conversation'],
        'ai.unanswered' => ['source' => 'ai_decision', 'events' => ['ai.decision.logged'], 'list' => 'conversation'],
        'ai.cost' => ['source' => 'ai_decision', 'events' => ['ai.decision.logged'], 'list' => 'conversation'],
        'ai.tokens' => ['source' => 'ai_decision', 'events' => ['ai.decision.logged'], 'list' => 'conversation'],
        'ai.answer_time' => ['source' => 'ai_decision', 'events' => ['ai.decision.logged'], 'dist' => true, 'list' => 'conversation'],
        'ai.anomaly' => ['source' => 'event', 'events' => ['ai.anomaly.detected'], 'list' => 'none'],
        'ai.provider_change' => ['source' => 'event', 'events' => ['ai.provider.health_changed'], 'list' => 'none'],
        'ai.switched' => ['source' => 'event', 'events' => ['ai.killswitch.changed'], 'list' => 'none'],
        'copilot.sent' => ['source' => 'ai_decision', 'events' => ['ai.decision.logged', 'message.sent'], 'list' => 'conversation'],
        'customer.intent' => ['source' => 'ai_decision', 'events' => ['ai.decision.logged'], 'list' => 'conversation'],
        // Doc 10 — the knowledge base
        'kb.self_service' => ['source' => 'ai_contact', 'events' => ['kb.article.viewed', 'kb.article.cited_by_ai', 'ticket.created'], 'list' => 'conversation'],
        'kb.viewed' => ['source' => 'event', 'events' => ['kb.article.viewed'], 'list' => 'none'],
        'kb.cited' => ['source' => 'event', 'events' => ['kb.article.cited_by_ai'], 'list' => 'conversation'],
        'kb.inserted' => ['source' => 'event', 'events' => ['kb.article.inserted_by_agent'], 'list' => 'conversation'],
        'kb.vote' => ['source' => 'kb_feedback', 'events' => ['kb.feedback.received'], 'list' => 'none'],
        'kb.vote_anomaly' => ['source' => 'event', 'events' => ['kb.feedback.anomaly'], 'list' => 'none'],
        // Doc 07 — what a person did
        'agent.active' => ['source' => 'activity', 'events' => ['message.sent', 'note.added', 'ticket.status_changed', 'ticket.assigned'], 'list' => 'none'],
        // Doc 08
        'customer.created' => ['source' => 'event', 'events' => ['customer.created'], 'list' => 'none'],
        'customer.merged' => ['source' => 'event', 'events' => ['customer.merged'], 'list' => 'none'],
        'ticket.split' => ['source' => 'event', 'events' => ['ticket.split'], 'list' => 'none'],
        // Doc 13 — the widget's day counters
        'widget.loaded' => ['source' => 'widget_day', 'events' => ['widget beacon: load'], 'list' => 'none', 'day' => true],
        'widget.opened' => ['source' => 'widget_day', 'events' => ['widget beacon: open'], 'list' => 'none', 'day' => true],
        'widget.failed' => ['source' => 'widget_day', 'events' => ['widget beacon: panel_error, mount_fail'], 'list' => 'none', 'day' => true],
        'widget.invited' => ['source' => 'widget_day', 'events' => ['widget beacon: proactive_shown'], 'list' => 'none', 'day' => true],
        'widget.invitation_taken' => ['source' => 'widget_day', 'events' => ['widget beacon: proactive_accepted'], 'list' => 'none', 'day' => true],
        // Doc 14 — SMS
        'sms.sent' => ['source' => 'sms', 'events' => ['sms.sent', 'sms.delivered', 'sms.undelivered', 'sms.expired'], 'list' => 'sms'],
        'sms.segments' => ['source' => 'sms', 'events' => ['sms.sent'], 'list' => 'sms'],
        'sms.cost' => ['source' => 'sms', 'events' => ['sms.sent'], 'list' => 'sms'],
        'sms.latency' => ['source' => 'sms', 'events' => ['sms.delivered'], 'dist' => true, 'list' => 'sms'],
        'sms.failed' => ['source' => 'sms', 'events' => ['sms.failed'], 'list' => 'sms'],
        'sms.skipped' => ['source' => 'sms', 'events' => ['sms.skipped'], 'list' => 'sms'],
        'sms.receipt_missing' => ['source' => 'sms', 'events' => ['sms.sent', 'sms.expired'], 'list' => 'sms'],
        'sms.contradiction' => ['source' => 'sms', 'events' => ['sms.delivered', 'sms.undelivered'], 'list' => 'sms'],
        'sms.optout' => ['source' => 'event', 'events' => ['sms.optout.added'], 'list' => 'none'],
        'sms.gateway_change' => ['source' => 'event', 'events' => ['sms.gateway.health_changed'], 'list' => 'none'],
        // Docs 02, 03, 04, 17 — the platform's own numbers
        'automation.guarded' => ['source' => 'event', 'events' => ['automation.loop_guard.tripped'], 'list' => 'none'],
        'signin.failed' => ['source' => 'event', 'events' => ['auth.login.failed'], 'list' => 'none'],
        'signin.succeeded' => ['source' => 'event', 'events' => ['auth.login.succeeded'], 'list' => 'none'],
        'rights.high_risk' => ['source' => 'event', 'events' => ['rbac.highrisk.granted'], 'list' => 'none'],
        'export.transcript' => ['source' => 'event', 'events' => ['transcript.exported'], 'list' => 'conversation'],
        'rights.denied' => ['source' => 'platform_day', 'events' => ['rbac.denied_checks (counter)'], 'list' => 'none', 'day' => true],
        'audit.written' => ['source' => 'platform_day', 'events' => ['audit_log'], 'list' => 'none', 'day' => true],
        'token.asleep' => ['source' => 'token', 'events' => ['auth.token.created', 'auth.token.revoked'], 'list' => 'none'],
        'retention.ran' => ['source' => 'event', 'events' => ['retention.completed'], 'list' => 'none'],
    ];

    /** @return list<string> */
    public function all(): array
    {
        return array_keys(self::FACTS);
    }

    public function known(string $fact): bool
    {
        return isset(self::FACTS[$fact]);
    }

    /** @return list<string> the facts whose single values are kept in the buckets (P15-3) */
    public function distributed(): array
    {
        return array_keys(array_filter(self::FACTS, static fn (array $fact): bool => ($fact['dist'] ?? false) === true));
    }

    public function sourceOf(string $fact): string
    {
        return $this->entry($fact)['source'];
    }

    /** @return list<string> */
    public function eventsOf(string $fact): array
    {
        return $this->entry($fact)['events'];
    }

    /** What the list behind the number is made of: ticket | message | conversation | sms | none. */
    public function listOf(string $fact): string
    {
        return $this->entry($fact)['list'];
    }

    public function daily(string $fact): bool
    {
        return ($this->entry($fact)['day'] ?? false) === true;
    }

    /** @return array{source: string, events: list<string>, dist?: true, list: string, day?: true} */
    private function entry(string $fact): array
    {
        return self::FACTS[$fact] ?? throw new InvalidArgumentException(sprintf('no fact is called "%s"', $fact));
    }
}
