<?php

declare(strict_types=1);

namespace App\Domain\Reports\Sources;

use App\Domain\Reports\Store\Fact;
use App\Domain\Tickets\Metrics\MetricExclusion;
use Illuminate\Support\Facades\DB;

/**
 * One satisfaction question (Doc 12 FR-25) and its answer. It belongs to whoever resolved: the AI, or the person who
 * held the ticket at that moment — so CSAT(AI) and CSAT(human) never mix (BR-05). An answer that is changed within its
 * hour is derived again.
 */
final class SurveyFacts implements FactSource
{
    public const TYPE = 'survey';

    public function __construct(private readonly EventTime $time, private readonly MetricExclusion $exclusion) {}

    public function type(): string
    {
        return self::TYPE;
    }

    public function allIdsSql(): string
    {
        return 'SELECT id::text FROM surveys WHERE tenant_id = ?';
    }

    public function within(): string
    {
        return " AND created_at < ?::timestamptz AND created_at >= ?::timestamptz - interval '31 days'";
    }

    public function facts(string $sourceId): array
    {
        $included = $this->exclusion->includedSql("coalesce(t.status, 'open')", 'coalesce(s.conversation_id, t.conversation_id)');
        /** @var object{ticket_id: ?string, conversation_id: ?string, by: string, sent_us: int|string, score: int|string|null, answered_us: int|string|null, resolved_us: int|string|null, channel: ?string, language: ?string}|null $row */
        $row = DB::selectOne('SELECT s.ticket_id, coalesce(s.conversation_id, t.conversation_id) AS conversation_id, s.resolver_type AS by, '.EventTime::us('s.sent_at').' AS sent_us, r.score, '
            .EventTime::us('r.responded_at').' AS answered_us, '.EventTime::us('e.occurred_at')." AS resolved_us, coalesce(c.channel, s.channel) AS channel, cu.language
               FROM surveys s
               LEFT JOIN survey_responses r ON r.survey_id = s.id
               LEFT JOIN tickets t ON t.id = s.ticket_id
               LEFT JOIN conversations c ON c.id = coalesce(s.conversation_id, t.conversation_id)
               LEFT JOIN customers cu ON cu.id = s.customer_id
               LEFT JOIN events e ON e.id = s.resolution_event_id
              WHERE s.id = ? AND t.merged_into IS NULL AND {$included}", [$sourceId]);
        if ($row === null) {
            return [];
        }
        $life = $row->ticket_id === null ? null : TicketTimeline::load($row->ticket_id, $this->time);
        $resolvedUs = (int) ($row->resolved_us ?? $row->sent_us);
        $agent = $row->by === 'ai' ? null : ($life?->at($resolvedUs)['assignee'] ?? null);
        $dims = $life?->dims($resolvedUs, $agent) ?? [
            'departmentId' => null, 'queueId' => null, 'teamIds' => [], 'agentId' => null, 'channel' => $row->channel, 'language' => $row->language,
            'priority' => null, 'tags' => [], 'rg' => false, 'ticketId' => null, 'conversationId' => $row->conversation_id, 'refType' => 'conversation', 'refId' => $row->conversation_id,
        ];
        if ($row->by === 'ai') {
            $dims['agentId'] = null;
            $dims['teamIds'] = [];
        }

        $facts = [new Fact('csat.sent', (int) $row->sent_us, 1.0, ...$dims, dims: ['by' => $row->by])];
        if ($row->score !== null && $row->answered_us !== null) {
            $facts[] = new Fact('csat.score', (int) $row->answered_us, (float) $row->score, ...$dims, dims: ['by' => $row->by, 'score' => (int) $row->score]);
        }

        return $facts;
    }
}
