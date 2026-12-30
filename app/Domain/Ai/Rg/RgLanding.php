<?php

declare(strict_types=1);

namespace App\Domain\Ai\Rg;

use Illuminate\Support\Facades\DB;

/**
 * Has a decided RG override (Doc 09 FR-13) been carried out? Asked in one way by the override
 * itself, by the classify job's retry and by the ticketless sweep. Read from the rows, never
 * remembered (C-09).
 *
 * Two parts, because the flag must not wait for the ticket:
 *
 *   FLAG_LANDED      the insert-only flag history names this decision. A flag a person cleared
 *                    since then stays cleared: the same decision never sets it again.
 *   TICKET_SETTLED   the decision's own ticket exists; or another RG ticket of this chat was still
 *                    open when the decision was made; or somebody cleared the flag. That is read
 *                    from the history, never from a missing flag alone: while two profiles are being
 *                    merged, the chat can name a profile that has not got the flag YET. So two things
 *                    must be true. The person whose chat this is now carries no flag (the living
 *                    profile, also when the chat still names one that was merged into it). And this
 *                    decision's flag was cleared: on the profile it landed on, or on one it was
 *                    carried to from there (RgFlagService::carry), after it came there.
 *
 * The SQL wants the aliases `d` (decision: id, created_at) and `c` (conversation: id, tenant_id, customer_id).
 *
 * The history is found by lists, not row by row: the decision's id sits in a jsonb column, and
 * under row-level security no index can serve that. So one question reads the history a few times,
 * however many decisions it asks about. The 7 days only keep that list short: an older decision reads as
 * "not landed", and ResumeHandoff's own look at the age of the message (stillWaits, 25 hours) is
 * what stops it from being carried out again.
 */
final class RgLanding
{
    public const TICKET_KEY = 'rg:';

    public const TEMPLATE_KEY = 'rg-override:';

    public const FLAG_LANDED = <<<'SQL'
        d.id::text IN (
            SELECT coalesce(h.excerpt_ref->>'decision_id', '') FROM rg_flag_history h
             WHERE h.action = 'set' AND h.source = 'ai' AND h.created_at > now() - interval '7 days')
        SQL;

    public const TICKET_SETTLED = <<<'SQL'
        (coalesce((
            WITH RECURSIVE owner AS (
                SELECT o.id, o.merged_into_id, o.rg_flag FROM customers o WHERE o.id = c.customer_id
                UNION
                SELECT n.id, n.merged_into_id, n.rg_flag FROM customers n JOIN owner ON n.id = owner.merged_into_id)
            SELECT NOT owner.rg_flag AND d.id::text IN (
                WITH RECURSIVE flagged AS (
                    SELECT coalesce(h.excerpt_ref->>'decision_id', '') AS decision, h.tenant_id, h.customer_id, h.created_at
                      FROM rg_flag_history h
                     WHERE h.action = 'set' AND h.source = 'ai' AND h.created_at > now() - interval '7 days'
                    UNION
                    SELECT flagged.decision, h.tenant_id, h.customer_id, h.created_at
                      FROM rg_flag_history h
                      JOIN flagged ON h.tenant_id = flagged.tenant_id AND h.created_at >= flagged.created_at
                                  AND h.excerpt_ref->>'from_customer_id' = flagged.customer_id::text
                     WHERE h.action = 'set' AND h.source = 'staff' AND h.created_at > now() - interval '7 days')
                SELECT flagged.decision FROM flagged
                  JOIN rg_flag_history e ON e.tenant_id = flagged.tenant_id AND e.customer_id = flagged.customer_id
                                        AND e.action = 'cleared' AND e.created_at > flagged.created_at)
              FROM owner WHERE owner.merged_into_id IS NULL), false)
         OR EXISTS (
            SELECT 1 FROM tickets k LEFT JOIN queues q ON q.id = k.queue_id
             WHERE k.tenant_id = c.tenant_id AND k.conversation_id = c.id
               AND (k.idempotency_key = 'rg:' || d.id::text
                    OR ((k.idempotency_key LIKE 'rg:%' OR q.is_rg)
                        AND (k.status IN ('new', 'open', 'pending_customer', 'pending_internal', 'escalated')
                             OR coalesce(k.resolved_at, k.closed_at) >= d.created_at)))))
        SQL;

    /** @return array{flag: bool, ticket: bool} */
    public function of(string $decisionId, string $conversationId): array
    {
        /** @var object{flag: bool, ticket: bool}|null $row */
        $row = DB::selectOne(
            'SELECT '.self::FLAG_LANDED.' AS flag, '.self::TICKET_SETTLED.' AS ticket
               FROM (SELECT CAST(:decision AS uuid) AS id, (SELECT created_at FROM ai_decisions WHERE id = :row) AS created_at) d
               JOIN conversations c ON c.id = :conversation',
            ['decision' => $decisionId, 'row' => $decisionId, 'conversation' => $conversationId],
        );

        return ['flag' => $row !== null && $row->flag, 'ticket' => $row !== null && $row->ticket];
    }

    public function complete(string $decisionId, string $conversationId): bool
    {
        $landed = $this->of($decisionId, $conversationId);

        return $landed['flag'] && $landed['ticket'];
    }
}
