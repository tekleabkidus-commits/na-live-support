<?php

declare(strict_types=1);

namespace App\Domain\Reports\Sources;

use App\Domain\Ai\DecisionLog\DecisionLogScope;
use App\Domain\Reports\Store\Fact;
use App\Domain\Reports\Store\ReportClock;
use App\Domain\Tickets\Metrics\MetricExclusion;
use App\Support\Settings\SettingsRepository;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * The chatbot's work in one chat, cut into CONTACTS (P15-9): a contact begins with a chatbot turn and ends when the AI
 * closes it, hands it over, or nothing happens for 24 hours. The honest triad (BR-05, Doc 09 R-06) is counted here:
 *
 *   ai.contact    at its beginning, with how it ended        resolution and handoff rate
 *   ai.resolved   at the closing answer
 *   ai.reopened   the customer came back within the reopening window (Doc 06 FR-08) after the AI had closed it
 *   ai.handoff    with its reason (Doc 09 FR-13)
 *
 * And Doc 10 FR-12's deflection: a chat that saw an article and brought no ticket within 24 hours.
 */
final class AiContactFacts implements FactSource
{
    public const TYPE = 'ai_contact';

    private const SILENCE_US = 86_400_000_000;

    public function __construct(
        private readonly EventTime $time,
        private readonly MetricExclusion $exclusion,
        private readonly DecisionLogScope $scope,
        private readonly SettingsRepository $settings,
        private readonly ReportClock $clock,
        private readonly TenantContext $context,
    ) {}

    public function type(): string
    {
        return self::TYPE;
    }

    public function allIdsSql(): string
    {
        return "SELECT DISTINCT conversation_id::text FROM (SELECT tenant_id, conversation_id, created_at AS at FROM ai_decisions WHERE surface = 'chatbot' AND conversation_id IS NOT NULL
                UNION ALL SELECT tenant_id, (payload->>'conversation_id')::uuid, occurred_at FROM events WHERE name IN ('kb.article.viewed', 'kb.article.cited_by_ai') AND payload->>'conversation_id' IS NOT NULL) c WHERE tenant_id = ?";
    }

    public function within(): string
    {
        return " AND at < ?::timestamptz AND at >= ?::timestamptz - interval '31 days'";
    }

    public function facts(string $sourceId): array
    {
        $included = $this->exclusion->includedSql("'open'", 'c.id');
        /** @var object{channel: string, channel_ref_id: string, business_connection_id: ?string, language: ?string, spam: bool}|null $chat */
        $chat = DB::selectOne("SELECT c.channel, c.channel_ref_id, c.business_connection_id, cu.language,
                (EXISTS (SELECT 1 FROM tickets t WHERE t.conversation_id = c.id AND t.status = 'spam')
                 AND NOT EXISTS (SELECT 1 FROM tickets t WHERE t.conversation_id = c.id AND t.status <> 'spam')) AS spam
               FROM conversations c LEFT JOIN customers cu ON cu.id = c.customer_id WHERE c.id = ? AND {$included}", [$sourceId]);
        if ($chat === null || $chat->spam) {
            return [];
        }

        return [...$this->contacts($sourceId, $chat), ...$this->articles($sourceId, $chat)];
    }

    /**
     * @param  object{channel: string, channel_ref_id: string, business_connection_id: ?string, language: ?string, spam: bool}  $chat
     * @return list<Fact>
     */
    private function contacts(string $conversationId, object $chat): array
    {
        /** @var list<object{id: string, action: ?string, intent: ?string, us: int|string, reason: ?string, ticket_id: ?string}> $turns */
        $turns = DB::select('SELECT d.id, d.action, d.intent, '.EventTime::us('d.created_at')." AS us, d.ticket_id,
                    coalesce((SELECT e.payload->>'reason' FROM events e WHERE e.tenant_id = d.tenant_id AND e.name = 'ai.handoff.created' AND e.occurred_at BETWEEN d.created_at - interval '1 day' AND d.created_at + interval '1 day' AND coalesce(e.payload->>'ticket_id', e.payload->>'source_ticket_id') = d.ticket_id::text AND e.payload->>'decision_id' = d.id::text LIMIT 1),
                             d.response_payload->>'handoff_reason') AS reason
               FROM ai_decisions d
              WHERE d.conversation_id = ? AND d.surface = 'chatbot' AND (d.task = 'chatbot_turn' OR d.action = 'handoff')
              ORDER BY d.created_at, d.id", [$conversationId]);
        if ($turns === []) {
            return [];
        }
        $rg = $this->scope->ofCases(static fn (string $row): string => "{$row}.conversation_id = ?::uuid AND {$row}.surface = 'chatbot'", [$conversationId]);

        /** @var list<array{from: int, last: int, end: ?string, end_us: int, reason: ?string, intent: ?string, rg: bool, ticket: ?string}> $contacts */
        $contacts = [];
        $open = null;
        foreach ($turns as $turn) {
            $us = (int) $turn->us;
            if ($open !== null && $us - $open['last'] > self::SILENCE_US) {
                $contacts[] = $open;
                $open = null;
            }
            $open ??= ['from' => $us, 'last' => $us, 'end' => null, 'end_us' => $us, 'reason' => null, 'intent' => null, 'rg' => false, 'ticket' => null];
            $open['last'] = $open['end_us'] = $us;
            $open['intent'] = $turn->intent ?? $open['intent'];
            $open['rg'] = $open['rg'] || isset($rg[$turn->id]);
            if ($turn->action === 'resolve') {
                $contacts[] = ['end' => 'resolved'] + $open;
                $open = null;
            } elseif ($turn->action === 'handoff' && $turn->reason !== null) { // the hand-over itself, not the model's wish for one
                $contacts[] = ['end' => 'handoff', 'reason' => $turn->reason, 'ticket' => $turn->ticket_id] + $open;
                $open = null;
            }
        }
        if ($open !== null) {
            $contacts[] = $open;
        }

        $days = $this->settings->get('tickets.reopen.days');
        $window = (is_numeric($days) ? (int) $days : 7) * 86_400_000_000;
        $now = $this->clock->nowUs();
        $facts = [];
        foreach ($contacts as $i => $contact) {
            $ended = $contact['end'] ?? ($now - $contact['last'] > self::SILENCE_US ? 'silent' : 'running');
            $dims = $this->dims($conversationId, $chat, $contact['ticket'], $contact['end_us'], $contact['rg']);
            $own = ['endpoint' => $chat->channel_ref_id, 'intent' => $contact['intent']];
            if ($ended !== 'running') { // not finished: it would make the rate look worse than it is
                $facts[] = new Fact('ai.contact', $contact['from'], ...$dims, dims: $own + ['ended' => $ended]);
            }
            if ($ended === 'handoff') {
                $facts[] = new Fact('ai.handoff', $contact['end_us'], ...$dims, dims: $own + ['reason' => $contact['reason']]);
            }
            if ($ended === 'resolved') {
                $facts[] = new Fact('ai.resolved', $contact['end_us'], ...$dims, dims: $own);
                if ($this->cameBack($conversationId, $contact['end_us'], $window)) {
                    $facts[] = new Fact('ai.reopened', $contact['end_us'], ...$dims, dims: $own);
                }
            }
        }

        return $facts;
    }

    /** The customer wrote again inside the window and it needed work: a new turn, a hand-over or a ticket. */
    private function cameBack(string $conversationId, int $endUs, int $window): bool
    {
        return DB::selectOne("SELECT 1 AS yes WHERE EXISTS (
                SELECT 1 FROM ai_decisions d WHERE d.conversation_id = ? AND d.surface = 'chatbot' AND (d.task = 'chatbot_turn' OR d.action = 'handoff') AND d.action IS DISTINCT FROM 'end_conversation'
                   AND d.created_at > 'epoch'::timestamptz + ? * interval '1 microsecond' AND d.created_at <= 'epoch'::timestamptz + ? * interval '1 microsecond')
             OR EXISTS (SELECT 1 FROM tickets t WHERE t.conversation_id = ? AND t.created_at > 'epoch'::timestamptz + ? * interval '1 microsecond' AND t.created_at <= 'epoch'::timestamptz + ? * interval '1 microsecond')",
            [$conversationId, $endUs, $endUs + $window, $conversationId, $endUs, $endUs + $window]) !== null;
    }

    /**
     * Views and citations of articles in this chat, and whether a ticket followed within 24 hours (fixtures/kb/analytics/doc15-stats.json).
     *
     * @param  object{channel: string, channel_ref_id: string, business_connection_id: ?string, language: ?string, spam: bool}  $chat
     * @return list<Fact>
     */
    private function articles(string $conversationId, object $chat): array
    {
        /** @var list<object{name: string, article_id: string, us: int|string, followed: bool, judged: bool}> $rows */
        $rows = DB::select("SELECT e.name, e.payload->>'article_id' AS article_id, ".EventTime::us('e.occurred_at')." AS us,
                    e.occurred_at < clock_timestamp() - interval '24 hours' AS judged,
                    EXISTS (SELECT 1 FROM tickets t WHERE t.conversation_id = (e.payload->>'conversation_id')::uuid AND t.created_at BETWEEN e.occurred_at AND e.occurred_at + interval '24 hours') AS followed
               FROM events e WHERE e.tenant_id = ? AND e.name IN ('kb.article.viewed', 'kb.article.cited_by_ai') AND e.payload->>'conversation_id' = ? ORDER BY e.occurred_at, e.id",
            [$this->context->tenantId(), $conversationId]);
        $facts = [];
        foreach ($rows as $row) {
            $us = (int) $row->us;
            $dims = $this->dims($conversationId, $chat, null, $us, false);
            $own = ['article' => $row->article_id, 'how' => $row->name === 'kb.article.viewed' ? 'view' : 'citation', 'endpoint' => $chat->channel_ref_id];
            if ($row->judged || $row->followed) {
                $facts[] = new Fact('kb.self_service', $us, ...$dims, dims: $own + ['ticket' => $row->followed]);
            }
        }

        return $facts;
    }

    /**
     * @param  object{channel: string, channel_ref_id: string, business_connection_id: ?string, language: ?string, spam: bool}  $chat
     * @return array{departmentId: ?string, queueId: ?string, teamIds: list<string>, channel: string, language: ?string, priority: ?string, tags: list<string>, rg: bool, ticketId: ?string, conversationId: string, refType: string, refId: string}
     */
    private function dims(string $conversationId, object $chat, ?string $ticketId, int $us, bool $rg): array
    {
        $life = $ticketId === null ? null : TicketTimeline::load($ticketId, $this->time);
        $of = $life?->dims($us + 5_000_000); // the hand-over's department is set a moment after the ticket is made

        return [
            'departmentId' => $of['departmentId'] ?? null, 'queueId' => $of['queueId'] ?? null, 'teamIds' => [], 'channel' => $chat->channel,
            'language' => $chat->language, 'priority' => $of['priority'] ?? null, 'tags' => $of['tags'] ?? [], 'rg' => $rg || $life?->rg === true,
            'ticketId' => $ticketId, 'conversationId' => $conversationId, 'refType' => 'conversation', 'refId' => $conversationId,
        ];
    }
}
