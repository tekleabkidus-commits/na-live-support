<?php

declare(strict_types=1);

namespace App\Domain\Reports\Sources;

use App\Domain\Reports\Store\Fact;
use App\Domain\Reports\Store\ReportClock;
use Illuminate\Support\Facades\DB;

/**
 * One chat on one local day: that it was active, and that it began (P15-12). The source is "{conversation id}@{day}",
 * the day as the company's calendar writes it, so a chat is counted once a day however much is said in it.
 */
final class ChatDayFacts implements FactSource
{
    public const TYPE = 'chat_day';

    public function __construct(private readonly ReportClock $clock, private readonly Countable $countable) {}

    public function type(): string
    {
        return self::TYPE;
    }

    public function allIdsSql(): string
    {
        $zone = str_replace("'", '', $this->clock->timezone());

        return "SELECT DISTINCT conversation_id::text || '@' || (created_at AT TIME ZONE '{$zone}')::date::text FROM messages WHERE tenant_id = ? AND NOT is_internal AND kind <> 'system'";
    }

    public function within(): string
    {
        return ' AND created_at < ?::timestamptz AND created_at >= ?::timestamptz';
    }

    public function facts(string $sourceId): array
    {
        [$conversationId, $day] = [...explode('@', $sourceId, 2), ''];
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) !== 1 || ! $this->countable->chat($conversationId)) {
            return [];
        }
        $zone = $this->clock->timezone();
        /** @var object{us: int|string|null, channel: string, endpoint: string, connection: ?string, language: ?string, began: bool} $row */
        $row = DB::selectOne('SELECT (SELECT '.EventTime::us('min(m.created_at)')." FROM messages m WHERE m.conversation_id = c.id AND NOT m.is_internal AND NOT m.quarantined AND m.kind <> 'system'
                       AND m.created_at >= (?::date)::timestamp AT TIME ZONE ? AND m.created_at < (?::date + 1)::timestamp AT TIME ZONE ?) AS us,
                    c.channel, c.channel_ref_id AS endpoint, c.business_connection_id AS connection, cu.language,
                    NOT EXISTS (SELECT 1 FROM messages m WHERE m.conversation_id = c.id AND NOT m.is_internal AND m.kind <> 'system' AND m.created_at < (?::date)::timestamp AT TIME ZONE ?) AS began
               FROM conversations c LEFT JOIN customers cu ON cu.id = c.customer_id WHERE c.id = ?", [$day, $zone, $day, $zone, $day, $zone, $conversationId]);
        if ($row->us === null) {
            return [];
        }
        $dims = ['channel' => $row->channel, 'language' => $row->language, 'dims' => ['endpoint' => $row->endpoint, 'connection' => $row->connection], 'conversationId' => $conversationId, 'refType' => 'conversation', 'refId' => $conversationId];
        $facts = [new Fact('chat.active', (int) $row->us, ...$dims)];
        if ($row->began) {
            $facts[] = new Fact('chat.started', (int) $row->us, ...$dims);
        }

        return $facts;
    }
}
