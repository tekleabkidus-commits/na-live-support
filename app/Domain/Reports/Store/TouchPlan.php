<?php

declare(strict_types=1);

namespace App\Domain\Reports\Store;

use App\Domain\Reports\Sources\ActivityFacts;
use App\Domain\Reports\Sources\AiContactFacts;
use App\Domain\Reports\Sources\AiDecisionFacts;
use App\Domain\Reports\Sources\ArticleVoteFacts;
use App\Domain\Reports\Sources\ChatDayFacts;
use App\Domain\Reports\Sources\EventFacts;
use App\Domain\Reports\Sources\EventTime;
use App\Domain\Reports\Sources\LineDayFacts;
use App\Domain\Reports\Sources\MessageFacts;
use App\Domain\Reports\Sources\SmsFactSource;
use App\Domain\Reports\Sources\SurveyFacts;
use App\Domain\Reports\Sources\TicketFacts;
use App\Domain\Reports\Sources\WidgetDayFacts;
use App\Domain\Reports\Support\Cast;
use App\Support\Events\EventCatalog;
use App\Support\Tenancy\TenantContext;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;

/**
 * Doc 15 T-02: which objects must be counted again because of an event. The event says WHERE to look and never how
 * much to add, so the same event twice, or two events in the wrong order, end in the same numbers (AC-06).
 */
final class TouchPlan
{
    /** Tickets whose event is their own: the ticket is derived again, whatever happened to it. */
    private const TICKET = [
        'ticket.created', 'ticket.status_changed', 'ticket.assigned', 'ticket.priority_changed', 'ticket.resolved', 'ticket.closed', 'ticket.reopened',
        'ticket.transferred', 'ticket.escalated', 'ticket.waiting', 'ticket.tagged', 'ticket.untagged', 'ticket.spam_marked', 'ticket.spam_unmarked', 'ticket.assignee_deactivated',
        'sla.instance.armed', 'sla.stage.changed', 'sla.warned', 'sla.breached', 'rescue.flagged', 'routing.starvation_boosted', 'macro.used', 'automation.rule.executed',
    ];

    /** After these the ticket counts differently for EVERYTHING that hangs on it: its messages, chats, ratings and AI decisions. */
    private const WHOLE_CASE = ['ticket.spam_marked', 'ticket.spam_unmarked', 'ticket.tagged', 'ticket.untagged', 'ticket.merged', 'ticket.unmerged'];

    /** Settings some facts are worked out with. A new value makes all of them other facts, the old ones too. */
    private const SETTINGS = [
        'ai.rate_card' => [AiDecisionFacts::TYPE, 'SELECT id::text FROM ai_decisions WHERE tenant_id = ? AND tokens_in + tokens_out > 0'],
        'tickets.reopen.days' => [AiContactFacts::TYPE, "SELECT DISTINCT conversation_id::text FROM ai_decisions WHERE tenant_id = ? AND surface = 'chatbot' AND action = 'resolve'"],
        'routing.estimator.band_thresholds_minutes' => [TicketFacts::TYPE, 'SELECT DISTINCT ticket_id::text FROM report_wait_estimates WHERE tenant_id = ?'],
    ];

    private const MESSAGE = ['message.received', 'message.queued', 'message.sent', 'message.delivered', 'message.failed', 'message.canceled', 'message.deleted', 'media.stored'];

    private const ARTICLE = ['kb.article.viewed', 'kb.article.cited_by_ai'];

    private const SMS = ['sms.queued', 'sms.held', 'sms.sent', 'sms.delivered', 'sms.undelivered', 'sms.failed', 'sms.skipped', 'sms.expired', 'sms.receipt.noted'];

    private const LINE = ['telegram.connection.active', 'telegram.connection.paused', 'telegram.connection.revoked', 'channel.health.changed'];

    public function __construct(private readonly TenantContext $context, private readonly Touches $touches, private readonly ReportClock $clock, private readonly EventTime $time) {}

    /** @return list<string> every event the reports listen to — the registry's rows are exactly these */
    public static function events(): array
    {
        $all = [
            ...self::TICKET, ...self::WHOLE_CASE, ...self::MESSAGE, ...self::SMS, ...self::LINE, ...array_keys(EventFacts::MAP),
            'note.added', 'ai.decision.logged', 'ai.handoff.created', 'ai.resolved', 'csat.sent', 'csat.received', 'csat.expired', 'kb.feedback.received', 'customer.updated', 'customer.unmerged', 'hours.calendar.updated', 'tenant.setting_changed', 'org.queue.updated',
        ];
        $all = array_values(array_unique($all));
        sort($all);

        return $all;
    }

    /** @param array<string, mixed> $payload */
    public function follow(string $eventId, string $name, array $payload, int $atUs): void
    {
        $ticketId = Cast::str($payload['ticket_id'] ?? $payload['source_ticket_id'] ?? null);
        $conversationId = Cast::str($payload['conversation_id'] ?? $payload['source_conversation_id'] ?? null);
        $out = [];

        if (isset(EventFacts::MAP[$name])) {
            $out[] = [EventFacts::TYPE, $eventId];
        }
        if ($ticketId !== null && in_array($name, self::TICKET, true)) {
            $out[] = [TicketFacts::TYPE, $ticketId];
        }
        if (str_starts_with($name, 'ticket.') && ($actor = $this->actor($payload)) !== null) {
            $out[] = [ActivityFacts::TYPE, ActivityFacts::id($actor, $atUs)];
        }
        if ($name === 'ticket.merged' || $name === 'ticket.unmerged' || $name === 'ticket.split') {
            foreach (['source_ticket_id', 'target_ticket_id', 'origin_ticket_id', 'new_ticket_id'] as $key) {
                if (($id = Cast::str($payload[$key] ?? null)) !== null) {
                    $out[] = [TicketFacts::TYPE, $id];
                }
            }
        }
        if ($name === 'ticket.created' && $conversationId !== null) {
            // The ticket is made a moment after the first message, and ends an article's chance to have answered alone.
            $out[] = [AiContactFacts::TYPE, $conversationId];
            $this->touches->addWhere(MessageFacts::TYPE, "SELECT id::text FROM messages WHERE tenant_id = ? AND conversation_id = ? AND created_at > 'epoch'::timestamptz + ? * interval '1 microsecond' - interval '10 minutes'", [$this->context->tenantId(), $conversationId, $atUs]);
        }
        if (in_array($name, self::MESSAGE, true)) {
            $out = [...$out, ...$this->message(Cast::str($payload['message_id'] ?? null))];
        }
        if ($name === 'note.added' && ($author = Cast::str($payload['author_id'] ?? null)) !== null) {
            $out[] = [ActivityFacts::TYPE, ActivityFacts::id($author, $atUs)];
        }
        if (in_array($name, ['ai.decision.logged', 'ai.handoff.created', 'ai.resolved'], true) && ($decision = Cast::str($payload['decision_id'] ?? null)) !== null) {
            $out[] = [AiDecisionFacts::TYPE, $decision];
            $conversationId ??= Cast::str(DB::table('ai_decisions')->where('id', $decision)->where('surface', 'chatbot')->value('conversation_id'));
            if ($conversationId !== null) {
                $out[] = [AiContactFacts::TYPE, $conversationId];
            }
        }
        if (in_array($name, self::ARTICLE, true) && $conversationId !== null) {
            $out[] = [AiContactFacts::TYPE, $conversationId];
        }
        if (str_starts_with($name, 'csat.') && ($survey = Cast::str($payload['survey_id'] ?? null)) !== null) {
            $out[] = [SurveyFacts::TYPE, $survey];
        }
        if (in_array($name, ['ticket.resolved', 'ticket.reopened', 'csat.received'], true) && $ticketId !== null) {
            // Doc 09 writes what became of a decision on these (its curve); a decision without this ticket stays as it is.
            $this->touches->addWhere(AiDecisionFacts::TYPE, 'SELECT id::text FROM ai_decisions WHERE tenant_id = ? AND ticket_id = ?', [$this->context->tenantId(), $ticketId]);
        }
        if (in_array($name, self::SMS, true) && ($sms = Cast::str($payload['sms_message_id'] ?? null)) !== null) {
            $out[] = [SmsFactSource::TYPE, $sms];
        }
        if ($name === 'kb.feedback.received' && ($vote = Cast::str($payload['feedback_id'] ?? null)) !== null) {
            $out[] = [ArticleVoteFacts::TYPE, $vote];
        }
        if (in_array($name, self::LINE, true)) {
            $line = $name === 'channel.health.changed' ? ['bot', Cast::str($payload['channel_ref_id'] ?? null)] : ['account', Cast::str($payload['connection_id'] ?? null)];
            if ($line[1] !== null) {
                $out[] = [LineDayFacts::TYPE, $line[0].':'.$line[1].'@'.gmdate('Y-m-d', intdiv($atUs, 1_000_000))];
            }
        }
        if (in_array($name, self::WHOLE_CASE, true) && $ticketId !== null) {
            $this->wholeCase($ticketId);
        }
        if ($name === 'ticket.waiting' && $ticketId !== null && $this->time->rgQueue(Cast::str($payload['queue'] ?? null))) {
            $this->wholeCase($ticketId); // from now on it is a responsible-gaming case, and so is what was counted before (P15-14)
        }
        if ($name === 'customer.updated' && in_array('language', Cast::strings($payload['changed'] ?? []), true)) {
            $this->wholeCustomer(Cast::str($payload['customer_id'] ?? null)); // the language is the customer's, as the tags are the ticket's: today's stands on all of it
        }
        if ($name === 'customer.merged' || $name === 'customer.unmerged') {
            foreach (['survivor_id', 'restored_id'] as $key) { // whose tickets are whose decides who came again (P15-7)
                $this->wholeCustomer(Cast::str($payload[$key] ?? null));
            }
        }
        $setting = $name === 'tenant.setting_changed' ? (self::SETTINGS[Cast::str($payload['key'] ?? null) ?? ''] ?? null) : null;
        if ($setting !== null) {
            $this->touches->addWhere($setting[0], $setting[1], [$this->context->tenantId()]);
        }
        if ($name === 'org.queue.updated' && in_array('is_rg', Cast::strings($payload['changed'] ?? []), true)) {
            /** @var object{id: ?string} $row */
            foreach (DB::select("SELECT DISTINCT payload->>'ticket_id' AS id FROM events WHERE tenant_id = ? AND name = 'ticket.waiting' AND payload->>'queue' = ?", [$this->context->tenantId(), Cast::str($payload['queue_id'] ?? null)]) as $row) {
                $row->id === null || $this->wholeCase($row->id);
            }
        }

        $this->touches->add($out);
    }

    /** @return list<array{0: string, 1: string}> */
    private function message(?string $messageId): array
    {
        if ($messageId === null) {
            return [];
        }
        /** @var object{conversation_id: string, author_type: string, author_id: ?string, direction: string, us: int|string}|null $row */
        $row = DB::selectOne('SELECT conversation_id, author_type, author_id, direction, '.EventTime::us('created_at').' AS us FROM messages WHERE id = ?', [$messageId]);
        if ($row === null) {
            return [];
        }
        $out = [[MessageFacts::TYPE, $messageId], [ChatDayFacts::TYPE, $row->conversation_id.'@'.$this->day((int) $row->us)]];
        if ($row->author_type === 'agent' && $row->author_id !== null) {
            $out[] = [ActivityFacts::TYPE, ActivityFacts::id($row->author_id, (int) $row->us)];
            // The first public answer of a person is the ticket's own time, whichever ticket was open then.
            $this->touches->addWhere(TicketFacts::TYPE, "SELECT id::text FROM tickets WHERE tenant_id = ? AND conversation_id = ? AND merged_into IS NULL AND (closed_at IS NULL OR closed_at > 'epoch'::timestamptz + ? * interval '1 microsecond')", [$this->context->tenantId(), $row->conversation_id, (int) $row->us]);
            $this->touches->addWhere(AiDecisionFacts::TYPE, "SELECT id::text FROM ai_decisions WHERE tenant_id = ? AND conversation_id = ? AND outcome_meta->>'message_id' = ?", [$this->context->tenantId(), $row->conversation_id, $messageId]);
        }
        if ($row->direction === 'in') {
            // "The customer came back after the invitation" (Doc 14 FR-19) is decided by this message.
            $this->touches->addWhere(SmsFactSource::TYPE, "SELECT s.id::text FROM sms_messages s JOIN conversations c ON c.customer_id = s.customer_id WHERE s.tenant_id = ? AND c.id = ? AND s.created_at > 'epoch'::timestamptz + ? * interval '1 microsecond' - interval '72 hours'", [$this->context->tenantId(), $row->conversation_id, (int) $row->us]);
        }

        return $out;
    }

    /** Everything that hangs on one ticket's chat. */
    private function wholeCase(string $ticketId): void
    {
        $this->chats('SELECT conversation_id FROM tickets WHERE id = ?', $ticketId);
        // A ticket that does not count makes the customer's next one no repeat, in whichever chat it is (P15-7).
        $this->touches->addWhere(TicketFacts::TYPE, 'SELECT id::text FROM tickets WHERE tenant_id = ? AND conversation_id IN (SELECT id FROM conversations WHERE customer_id = (SELECT customer_id FROM tickets WHERE id = ?))', [$this->context->tenantId(), $ticketId]);
    }

    private function wholeCustomer(?string $customerId): void
    {
        if ($customerId !== null) {
            $this->chats('SELECT id FROM conversations WHERE customer_id = ?', $customerId);
        }
    }

    /** A widget that was a trial, or became one (BR-02): its chats and its own counters, from the first day on. */
    public function wholeWidget(string $widgetId): void
    {
        $this->chats('SELECT id FROM conversations WHERE channel_ref_id = ?', $widgetId);
        $this->touches->addWhere(WidgetDayFacts::TYPE, "SELECT widget_id::text || '@' || day::text FROM widget_health_counters WHERE tenant_id = ? AND widget_id = ?", [$this->context->tenantId(), $widgetId]);
    }

    /** Everything that was said, decided and done in some chats. `$which` is a query with one value that yields their ids. */
    private function chats(string $which, string $value): void
    {
        $tenantId = $this->context->tenantId();
        $this->touches->addWhere(TicketFacts::TYPE, "SELECT id::text FROM tickets WHERE tenant_id = ? AND conversation_id IN ({$which})", [$tenantId, $value]);
        $this->touches->addWhere(MessageFacts::TYPE, "SELECT id::text FROM messages WHERE tenant_id = ? AND conversation_id IN ({$which})", [$tenantId, $value]);
        $this->touches->addWhere(ChatDayFacts::TYPE, "SELECT DISTINCT conversation_id::text || '@' || (created_at AT TIME ZONE ?)::date::text FROM messages WHERE tenant_id = ? AND conversation_id IN ({$which})", [$this->clock->timezone(), $tenantId, $value]);
        $this->touches->addWhere(AiDecisionFacts::TYPE, "SELECT id::text FROM ai_decisions WHERE tenant_id = ? AND conversation_id IN ({$which})", [$tenantId, $value]);
        $this->touches->addWhere(AiContactFacts::TYPE, "SELECT id::text FROM conversations WHERE tenant_id = ? AND id IN ({$which})", [$tenantId, $value]);
        $this->touches->addWhere(SurveyFacts::TYPE, "SELECT id::text FROM surveys WHERE tenant_id = ? AND customer_id IN (SELECT customer_id FROM conversations WHERE id IN ({$which}))", [$tenantId, $value]);
        $this->touches->addWhere(ActivityFacts::TYPE, "SELECT DISTINCT author_id::text || '@' || (extract(epoch from date_trunc('hour', created_at)))::bigint FROM messages WHERE tenant_id = ? AND author_type = 'agent' AND author_id IS NOT NULL AND conversation_id IN ({$which})
                UNION SELECT DISTINCT e.payload->>'actor_id' || '@' || (extract(epoch from date_trunc('hour', e.occurred_at)))::bigint FROM tickets t JOIN events e ON coalesce(e.payload->>'ticket_id', e.payload->>'source_ticket_id') = t.id::text
                       WHERE t.conversation_id IN ({$which}) AND e.tenant_id = ? AND e.name LIKE 'ticket.%' AND e.payload->>'actor_type' = 'staff' AND e.payload->>'actor_id' IS NOT NULL",
            [$tenantId, $value, $value, $tenantId]);
        // The article events have an index on the chat (events_article_chat); of the others only few names know a chat at all.
        $ofChats = array_filter(array_keys(EventFacts::MAP), static fn (string $name): bool => in_array('conversation_id', EventCatalog::definition($name)['payload'], true));
        foreach ([array_intersect($ofChats, self::ARTICLE), array_diff($ofChats, self::ARTICLE)] as $names) {
            $this->touches->addWhere(EventFacts::TYPE, "SELECT id::text FROM events WHERE tenant_id = ? AND name IN ('".implode("', '", $names)."') AND payload->>'conversation_id' IN (SELECT w.id::text FROM ({$which}) w(id))", [$tenantId, $value]);
        }
    }

    /**
     * A member of staff who did it, never a customer, the AI or the system.
     *
     * @param  array<string, mixed>  $payload
     */
    private function actor(array $payload): ?string
    {
        $by = Cast::str($payload['by'] ?? null);
        if ($by !== null) {
            return $by === 'system' ? null : $by;
        }

        return ($payload['actor_type'] ?? null) === 'staff' ? Cast::str($payload['actor_id'] ?? null) : null;
    }

    private function day(int $us): string
    {
        return (new DateTimeImmutable('@'.intdiv($us, 1_000_000)))->setTimezone(new DateTimeZone($this->clock->timezone()))->format('Y-m-d');
    }
}
