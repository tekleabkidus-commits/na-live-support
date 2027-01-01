<?php

declare(strict_types=1);

namespace App\Domain\Reports\Sources;

use App\Domain\Reports\Store\Fact;
use App\Domain\Reports\Support\Cast;
use App\Domain\Tickets\Metrics\MetricExclusion;
use Illuminate\Support\Facades\DB;

/**
 * One public message: in or out, what became of it, its files, and — for a person's reply — how long the customer had
 * waited for it. A failure is counted in the hour the message was written, so sent, delivered and failed always belong
 * together. Notes and quarantined messages are nobody's traffic and give nothing.
 */
final class MessageFacts implements FactSource
{
    public const TYPE = 'message';

    /** @var array<string, ?TicketTimeline> */
    private array $lives = [];

    public function __construct(private readonly EventTime $time, private readonly MetricExclusion $exclusion) {}

    public function type(): string
    {
        return self::TYPE;
    }

    public function allIdsSql(): string
    {
        return 'SELECT id::text FROM messages WHERE tenant_id = ? AND NOT is_internal';
    }

    public function within(): string
    {
        return ' AND created_at < ?::timestamptz AND created_at >= ?::timestamptz';
    }

    public function facts(string $sourceId): array
    {
        $included = $this->exclusion->includedSql("'open'", 'm.conversation_id');
        /** @var object{id: string, conversation_id: string, direction: string, author_type: string, author_id: ?string, kind: string, media: string, language: ?string, delivery_state: ?string, delivery_error: ?string, us: int|string, channel: string, channel_ref_id: string, business_connection_id: ?string, customer_language: ?string, ticket_id: ?string}|null $row */
        $row = DB::selectOne('SELECT m.id, m.conversation_id, m.direction, m.author_type, m.author_id, m.kind, m.media, m.language, m.delivery_state, m.delivery_error, '.EventTime::us('m.created_at')." AS us,
                    c.channel, c.channel_ref_id, c.business_connection_id, cu.language AS customer_language,
                    (SELECT t.id FROM tickets t WHERE t.conversation_id = m.conversation_id AND t.origin_ticket_id IS NULL AND t.created_at <= m.created_at + interval '1 minute' ORDER BY t.created_at DESC LIMIT 1) AS ticket_id
               FROM messages m JOIN conversations c ON c.id = m.conversation_id LEFT JOIN customers cu ON cu.id = c.customer_id
              WHERE m.id = ? AND NOT m.is_internal AND NOT m.quarantined AND m.kind <> 'system' AND {$included}", [$sourceId]);
        if ($row === null) {
            return [];
        }
        $life = $this->life($row->ticket_id);
        if ($life !== null && $life->excluded) {
            return [];
        }
        $us = (int) $row->us;
        $agent = $row->author_type === 'agent' ? $row->author_id : null;
        $dims = $life?->dims($us, $agent) ?? [
            'departmentId' => null, 'queueId' => null, 'teamIds' => $this->time->teamsOf($agent, $us), 'agentId' => null, 'channel' => $row->channel,
            'language' => $row->customer_language, 'priority' => null, 'tags' => [], 'rg' => false, 'ticketId' => null, 'conversationId' => $row->conversation_id,
        ];
        $dims['agentId'] = $agent;
        $dims['conversationId'] = $row->conversation_id;
        $dims['refType'] = 'message';
        $dims['refId'] = $row->id;
        $own = ['by' => $row->author_type, 'endpoint' => $row->channel_ref_id, 'connection' => $row->business_connection_id];

        $facts = [];
        if ($row->direction === 'in') {
            $facts[] = new Fact('message.in', $us, ...$dims, dims: $own);
        } else {
            $facts[] = new Fact('message.out', $us, ...$dims, dims: $own);
            if (in_array($row->delivery_state, ['sent', 'delivered'], true)) {
                $facts[] = new Fact('message.delivered', $us, ...$dims, dims: $own);
            } elseif ($row->delivery_state === 'failed_final') {
                $facts[] = new Fact('message.failed', $us, ...$dims, dims: $own + ['reason' => Cast::str(Cast::map($row->delivery_error)['reason'] ?? null) ?? 'unknown']);
            }
            if ($agent !== null && ($waited = $this->waited($row->conversation_id, $us)) !== null) {
                $facts[] = new Fact('message.response', $us, $waited, ...$dims, dims: $own);
            }
        }
        $files = json_decode($row->media, true);
        if (is_array($files) && $files !== []) {
            $facts[] = new Fact('message.media', $us, (float) count($files), ...$dims, dims: $own + ['kind' => $row->kind]);
        }

        return $facts;
    }

    /**
     * Seconds from the first customer message nobody had answered to this reply; null when nothing was waiting. What the channel's
     * own self-service answers (a command, a press on its menu) waits for nobody, unless it asks for a person: the reply clocks of
     * the service targets leave it out in the same way.
     */
    private function waited(string $conversationId, int $us): ?float
    {
        /** @var object{us: int|string|null} $first */
        $first = DB::selectOne('SELECT min(m.us) AS us FROM (
                SELECT '.EventTime::us('created_at')." AS us FROM messages
                 WHERE conversation_id = ? AND direction = 'in' AND NOT quarantined AND kind <> 'system'
                   AND (channel_meta->'self_service' IS NULL OR channel_meta->'self_service'->>'for_staff' = 'true') AND created_at < 'epoch'::timestamptz + ? * interval '1 microsecond'
                   AND created_at > coalesce((SELECT max(created_at) FROM messages WHERE conversation_id = ? AND direction = 'out' AND author_type IN ('agent', 'ai') AND NOT is_internal
                                                 AND created_at < 'epoch'::timestamptz + ? * interval '1 microsecond'), '-infinity'::timestamptz)) m",
            [$conversationId, $us, $conversationId, $us]);

        return $first->us === null ? null : round(($us - (int) $first->us) / 1_000_000);
    }

    private function life(?string $ticketId): ?TicketTimeline
    {
        if ($ticketId === null) {
            return null;
        }
        if (! array_key_exists($ticketId, $this->lives)) {
            if (count($this->lives) > 200) {
                $this->lives = [];
            }
            $this->lives[$ticketId] = TicketTimeline::load($ticketId, $this->time);
        }

        return $this->lives[$ticketId];
    }
}
