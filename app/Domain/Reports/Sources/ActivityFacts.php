<?php

declare(strict_types=1);

namespace App\Domain\Reports\Sources;

use App\Domain\Reports\Store\Fact;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * BR-07 / Doc 07 BR-06: active time comes from what a person DID — a message or note written, a ticket moved — and never
 * from Online, Away or Offline. Each five-minute slot with at least one such act counts as five minutes (P15-10).
 *
 * The source is one person in one hour: "{user id}@{hour, seconds since 1970}".
 */
final class ActivityFacts implements FactSource
{
    public const TYPE = 'activity';

    public const SLOT_SECONDS = 300;

    public function __construct(private readonly EventTime $time, private readonly TenantContext $context, private readonly Countable $countable) {}

    public function type(): string
    {
        return self::TYPE;
    }

    public static function id(string $userId, int $atUs): string
    {
        return $userId.'@'.(intdiv($atUs, 3_600_000_000) * 3600);
    }

    public function allIdsSql(): string
    {
        // A message, a note or a change on a ticket: the same three that facts() reads.
        return "SELECT DISTINCT who || '@' || (extract(epoch from date_trunc('hour', at)))::bigint FROM (
                    SELECT tenant_id, author_id::text AS who, created_at AS at FROM messages WHERE author_type = 'agent' AND author_id IS NOT NULL
                    UNION ALL SELECT tenant_id, coalesce(payload->>'actor_id', payload->>'by'), occurred_at FROM events WHERE name LIKE 'ticket.%' AND coalesce(payload->>'actor_id', nullif(payload->>'by', 'system')) IS NOT NULL
                       AND coalesce(payload->>'actor_type', 'staff') = 'staff') acts WHERE tenant_id = ?";
    }

    public function within(): string
    {
        return " AND at < ?::timestamptz AND at >= ?::timestamptz - interval '1 hour'";
    }

    public function facts(string $sourceId): array
    {
        [$userId, $hour] = [...explode('@', $sourceId, 2), '0'];
        $from = (int) $hour;
        if ($from <= 0) {
            return [];
        }
        /** @var list<object{slot: int|string}> $slots */
        $slots = DB::select("SELECT DISTINCT floor(extract(epoch from acted_at) / ?)::bigint AS slot FROM (
                SELECT m.created_at AS acted_at FROM messages m WHERE m.tenant_id = ? AND m.author_type = 'agent' AND m.author_id = ? AND m.created_at >= to_timestamp(?) AND m.created_at < to_timestamp(?) AND {$this->countable->chatSql('m.conversation_id')}
                UNION ALL
                SELECT e.occurred_at FROM events e WHERE e.tenant_id = ? AND e.occurred_at >= to_timestamp(?) AND e.occurred_at < to_timestamp(?) AND e.name LIKE 'ticket.%' AND coalesce(e.payload->>'actor_type', 'staff') = 'staff'
                   AND NOT EXISTS (SELECT 1 FROM tickets t WHERE t.id = (e.payload->>'ticket_id')::uuid AND NOT ({$this->countable->chatSql('t.conversation_id')}))
                   AND coalesce(e.payload->>'actor_id', e.payload->>'by') = ?) acts ORDER BY 1",
            [self::SLOT_SECONDS, $this->context->tenantId(), $userId, $from, $from + 3600, $this->context->tenantId(), $from, $from + 3600, $userId]);

        $facts = [];
        foreach ($slots as $slot) {
            $us = (int) $slot->slot * self::SLOT_SECONDS * 1_000_000;
            $facts[] = new Fact('agent.active', $us, (float) self::SLOT_SECONDS, departmentId: $this->departmentOf($userId, $us), teamIds: $this->time->teamsOf($userId, $us), agentId: $userId, refType: 'activity', refId: $userId);
        }

        return $facts;
    }

    /** The person's own department at that time (EC-04), so that a department lead's scope finds their team's work. */
    private function departmentOf(string $userId, int $atUs): ?string
    {
        /** @var object{department_id: string}|null $row */
        $row = DB::selectOne("SELECT department_id FROM user_departments WHERE tenant_id = ? AND user_id = ? AND created_at <= 'epoch'::timestamptz + ? * interval '1 microsecond' AND (ended_at IS NULL OR ended_at > 'epoch'::timestamptz + ? * interval '1 microsecond')
              ORDER BY (kind = 'direct') DESC, created_at, id LIMIT 1", [$this->context->tenantId(), $userId, $atUs, $atUs]);

        return $row?->department_id;
    }
}
