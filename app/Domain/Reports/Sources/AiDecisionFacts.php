<?php

declare(strict_types=1);

namespace App\Domain\Reports\Sources;

use App\Domain\Ai\DecisionLog\DecisionLogScope;
use App\Domain\Ai\Quota\CostCard;
use App\Domain\Reports\Store\Fact;
use App\Domain\Tickets\Metrics\MetricExclusion;
use Illuminate\Support\Facades\DB;

/**
 * One row of the decision log (Doc 09 T-08): what it cost, how sure it was and what became of it, which subject it
 * recognised, which question it could not answer, and which of its texts an agent sent (FR-16). Rows of a
 * responsible-gaming case are marked, so a person without that right never counts them (Doc 08 BR-03).
 */
final class AiDecisionFacts implements FactSource
{
    public const TYPE = 'ai_decision';

    public function __construct(
        private readonly EventTime $time,
        private readonly MetricExclusion $exclusion,
        private readonly DecisionLogScope $scope,
        private readonly CostCard $cost,
    ) {}

    public function type(): string
    {
        return self::TYPE;
    }

    public function allIdsSql(): string
    {
        return 'SELECT id::text FROM ai_decisions WHERE tenant_id = ?';
    }

    public function within(): string
    {
        return ' AND created_at < ?::timestamptz AND created_at >= ?::timestamptz';
    }

    public function facts(string $sourceId): array
    {
        // The month first: with it PostgreSQL plans for one partition instead of thirteen, which takes longer than the reading itself.
        $at = DB::scalar('SELECT created_at::text FROM ai_decisions WHERE id = ?', [$sourceId]);
        if (! is_string($at)) {
            return [];
        }
        // The copilot writes for the agent on the ticket of that moment, and its log names only the conversation.
        $writtenFor = '(SELECT w.id FROM tickets w WHERE w.conversation_id = d.conversation_id AND w.origin_ticket_id IS NULL AND w.created_at <= d.created_at ORDER BY w.created_at DESC LIMIT 1)';
        $included = $this->exclusion->includedSql("coalesce(t.status, 'open')", 'd.conversation_id');
        /** @var object{surface: string, task: string, provider: string, action: ?string, outcome: ?string, intent: ?string, confidence: string|float|null, tokens_in: int|string, tokens_out: int|string, latency_ms: int|string, conversation_id: ?string, ticket_id: ?string, endpoint_ref: ?string, us: int|string, reason: ?string, message_id: ?string, sent_message_id: ?string, channel: ?string, language: ?string, author_id: ?string, sent_us: int|string|null}|null $row */
        $row = DB::selectOne('SELECT d.surface, d.task, d.provider, d.action, d.outcome, d.intent, d.confidence, d.tokens_in, d.tokens_out, d.latency_ms, d.conversation_id, t.id AS ticket_id, d.endpoint_ref,
                    '.EventTime::us('d.created_at')." AS us, d.message_id, d.outcome_meta->>'message_id' AS sent_message_id,
                    coalesce(d.response_payload->>'handoff_reason', d.outcome_meta->>'handoff_reason') AS reason, c.channel, coalesce(d.language, cu.language) AS language, m.author_id, ".EventTime::us('m.created_at')." AS sent_us
               FROM ai_decisions d
               LEFT JOIN conversations c ON c.id = d.conversation_id
               LEFT JOIN customers cu ON cu.id = c.customer_id
               LEFT JOIN tickets t ON t.id = coalesce(d.ticket_id, CASE WHEN d.surface = 'copilot' THEN {$writtenFor} END)
               LEFT JOIN messages m ON m.id = (d.outcome_meta->>'message_id')::uuid AND m.conversation_id = d.conversation_id
              WHERE d.id = ? AND d.created_at = ? AND (d.conversation_id IS NULL OR {$included})", [$sourceId, $at]);
        if ($row === null) {
            return [];
        }
        $rg = $this->scope->ofCases(static fn (string $row): string => "{$row}.id = ?::uuid AND {$row}.created_at = ?::timestamptz", [$sourceId, $at]) !== [];
        $us = (int) $row->us;
        $life = $row->ticket_id === null ? null : TicketTimeline::load($row->ticket_id, $this->time);
        $of = $life?->dims($us);
        $dims = [
            'departmentId' => $of['departmentId'] ?? null, 'queueId' => $of['queueId'] ?? null, 'channel' => $row->channel, 'language' => $row->language,
            'priority' => $of['priority'] ?? null, 'tags' => $of['tags'] ?? [], 'rg' => $rg || $life?->rg === true, 'ticketId' => $row->ticket_id, 'conversationId' => $row->conversation_id,
            'refType' => $row->conversation_id === null ? 'ai_decision' : 'conversation', 'refId' => $row->conversation_id ?? $sourceId,
        ];
        $own = ['endpoint' => $row->endpoint_ref];
        $facts = [];

        $tokens = (int) $row->tokens_in + (int) $row->tokens_out;
        if ($tokens > 0) {
            $cost = $this->cost->costOf($row->provider, (int) $row->tokens_in, (int) $row->tokens_out);
            $spend = $own + ['surface' => $row->surface, 'task' => $row->task, 'provider' => $row->provider];
            $facts[] = new Fact('ai.cost', $us, $cost['amount'], ...$dims, dims: $spend + ['currency' => $cost['currency']]);
            $facts[] = new Fact('ai.tokens', $us, (float) $tokens, ...$dims, dims: $spend);
        }
        if ($row->surface === 'chatbot' && $row->task === 'chatbot_turn' && (int) $row->latency_ms > 0) {
            $facts[] = new Fact('ai.answer_time', $us, round((int) $row->latency_ms / 1000, 1), ...$dims, dims: $own);
        }
        if ($row->confidence !== null && in_array($row->surface, ['chatbot', 'copilot'], true)) {
            // The curve of Doc 09 FR-20 (WeeklyOutputs::calibrationCurve): ten steps of confidence against what became of it.
            $result = match (true) {
                in_array($row->outcome, ['resolved', 'csat_scored'], true) => 'resolved', // a rating is given after a resolution
                $row->outcome === 'resolved_then_reopened' => 'reopened',
                $row->action === 'handoff' => 'handoff',
                $row->outcome === 'discarded' => 'discarded',
                default => 'other',
            };
            $facts[] = new Fact('ai.confidence', $us, round((float) $row->confidence * 100, 2), ...$dims, dims: $own + ['step' => min(9, (int) floor((float) $row->confidence * 10)), 'result' => $result]);
        }
        if ($row->task === 'classify_message' && $row->intent !== null && $row->intent !== 'spam' && $row->action !== 'handoff') {
            $facts[] = new Fact('customer.intent', $us, 1.0, ...$dims, dims: $own + ['intent' => $row->intent]);
        }
        if (($row->surface === 'chatbot' && $row->action === 'handoff' && $row->reason === 'no_grounding') || ($row->surface === 'copilot' && $row->action === 'low_confidence_locked')) {
            $facts[] = new Fact('ai.unanswered', $us, 1.0, ...$dims, dims: $own + ['intent' => $row->intent ?? 'other', 'where' => $row->surface]);
        }
        if ($row->surface === 'copilot' && in_array($row->outcome, ['inserted_unedited', 'inserted_edited'], true) && $row->author_id !== null && $row->sent_us !== null) {
            $sentUs = (int) $row->sent_us;
            $facts[] = new Fact('copilot.sent', $sentUs, 1.0, ...($dims + ['teamIds' => $this->time->teamsOf($row->author_id, $sentUs), 'agentId' => $row->author_id]), dims: ['task' => $row->task, 'edited' => $row->outcome === 'inserted_edited']);
        }

        return $facts;
    }
}
