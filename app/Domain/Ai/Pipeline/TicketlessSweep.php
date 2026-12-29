<?php

declare(strict_types=1);

namespace App\Domain\Ai\Pipeline;

use App\Jobs\Ai\ClassifyInboundMessage;
use App\Jobs\Ai\ResumeHandoff;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Finds a customer's message that nobody is going to look at, and sends it through the
 * normal door again (Doc 09 FR-07; Doc 06 FR-11).
 *
 * WHY IT CAN HAPPEN. A conversation's first ticket is made in one place: the job
 * ClassifyInboundMessage (queue "ai") hands the conversation to a human. A job lives in the
 * queue cache; when the cache loses its data the message stays in the thread with no job
 * and no ticket. With AI switched off that is EVERY first message.
 *
 * WHAT IT TAKES — for the bound tenant, in database time (C-11):
 *   the NEWEST customer message of an active conversation (a burst is decided at its tail,
 *   Doc 04 EC-01), not quarantined, customer not blocked, between 60 seconds and 24 hours
 *   old, whose conversation has NO ticket of any kind, and
 *
 *   (a) that has no classify decision and no reply after it
 *       → ClassifyInboundMessage for its own `message.received` event: the door itself.
 *         AI on and the chatbot allowed here: the door answers and makes NO ticket.
 *         AI off, or not allowed: the door hands off, which makes the ticket.
 *   (b) whose classify decision says "hand off" (handoff_path, bypass_handoff, rg_override)
 *       → ResumeHandoff: the decided route, run again by its own executor.
 *
 * WHAT IT LEAVES:
 *   - a conversation that has ANY ticket. Reopening an old one is TicketReopenConsumer's
 *     door (Doc 06 BR-05: reopen beats duplicate); a handoff here would make a duplicate;
 *   - a message somebody answered. The AI's decision rows are written by a job of their
 *     own (PersistAiDecisions), which can be lost like any other; a reply after the
 *     message proves the door was used, so the AI never answers one message twice;
 *   - a message older than 24 hours: the first run must not open tickets for old chats.
 *
 * SAFE TO RUN TWICE (C-09). The sweep writes nothing itself. Both jobs look again under
 * the message's turn lock and change nothing when the message is decided or the chat has
 * a ticket. A message is sent through at most once in RESEND_AFTER_SECONDS, so a slow
 * queue is not filled with copies; that memory is a cache entry and may be lost — the
 * jobs are what makes a copy harmless.
 */
final class TicketlessSweep
{
    public const OLDER_THAN_SECONDS = 60;

    public const NEWER_THAN_HOURS = 24;

    public const RESEND_AFTER_SECONDS = 600;

    /** Which tenants have a customer message in the window at all (the walk's candidate list). */
    public const TENANTS_WITH_RECENT_MESSAGES = <<<'SQL'
        SELECT tenant_id FROM conversations
         WHERE state = 'active'
           AND last_customer_message_at > now() - interval '24 hours'
           AND last_customer_message_at < now() - interval '60 seconds'
        SQL;

    private const CANDIDATES = <<<'SQL'
        SELECT c.id AS conversation_id, m.id AS message_id, d.id AS decision_id, e.id AS event_id
          FROM conversations c
          JOIN customers cu ON cu.id = c.customer_id AND NOT cu.blocked
          JOIN LATERAL (
                SELECT x.id, x.created_at
                  FROM messages x
                 WHERE x.conversation_id = c.id
                   AND x.created_at > now() - make_interval(hours => :hours)
                   AND x.direction = 'in' AND x.author_type = 'customer' AND NOT x.quarantined
                 ORDER BY x.created_at DESC, x.id DESC
                 LIMIT 1) m ON true
          LEFT JOIN LATERAL (
                SELECT x.id, x.action
                  FROM ai_decisions x
                 WHERE x.message_id = m.id AND x.task = 'classify_message'
                   AND x.created_at > m.created_at - interval '5 minutes'
                   AND x.request_payload->'refresh' IS NULL
                 ORDER BY x.created_at, x.id
                 LIMIT 1) d ON true
          LEFT JOIN LATERAL (
                SELECT x.id
                  FROM events x
                 WHERE x.name = 'message.received'
                   AND x.occurred_at > m.created_at - interval '5 minutes'
                   AND x.payload->>'message_id' = m.id::text
                 LIMIT 1) e ON true
         WHERE c.state = 'active'
           AND c.last_customer_message_at > now() - make_interval(hours => :hours)
           AND m.created_at < now() - make_interval(secs => :seconds)
           AND NOT EXISTS (SELECT 1 FROM tickets k WHERE k.conversation_id = c.id)
           AND CASE WHEN d.id IS NOT NULL THEN d.action IN ('handoff_path', 'bypass_handoff', 'rg_override')
                    ELSE e.id IS NOT NULL AND NOT EXISTS (
                        SELECT 1 FROM messages a
                         WHERE a.conversation_id = c.id AND a.created_at > m.created_at
                           AND a.direction = 'out' AND a.author_type IN ('ai', 'agent') AND a.kind <> 'note' AND NOT a.is_internal
                           AND coalesce(a.client_idempotency_key, '') NOT LIKE 'unsupported:%')
               END
         ORDER BY m.created_at, m.id
         LIMIT :limit
        SQL;

    public function __construct(private readonly TenantContext $context) {}

    /**
     * One pass for the bound tenant.
     *
     * @return int how many messages were sent through the door (with $dryRun: would be)
     */
    public function sweep(int $limit, bool $dryRun = false): int
    {
        $tenantId = $this->context->tenantId();

        /** @var list<object{conversation_id: string, message_id: string, decision_id: ?string, event_id: ?string}> $rows */
        $rows = DB::select(self::CANDIDATES, [
            'hours' => self::NEWER_THAN_HOURS,
            'seconds' => self::OLDER_THAN_SECONDS,
            'limit' => max(1, $limit),
        ]);

        if ($dryRun) {
            return count($rows);
        }

        $sent = 0;

        foreach ($rows as $row) {
            if (! $this->firstInAWhile($tenantId, $row->message_id)) {
                continue;
            }

            // The tenant is named, not taken from the air: on the sync driver the job
            // before this one has already come and gone through the context.
            $job = $row->decision_id !== null
                ? new ResumeHandoff($row->decision_id)
                : new ClassifyInboundMessage((string) $row->event_id);
            $job->tenantId = $tenantId;

            dispatch($job);
            $sent++;
        }

        return $sent;
    }

    /**
     * C-07: tenant-prefixed, with a TTL, never the truth. Invalidation: none needed — it
     * only spaces out repeats. A cache that is away means "send": the jobs are idempotent.
     */
    private function firstInAWhile(string $tenantId, string $messageId): bool
    {
        try {
            return Cache::add(sprintf('t:%s:ticketless-sweep:%s', $tenantId, $messageId), 1, self::RESEND_AFTER_SECONDS);
        } catch (Throwable) {
            return true;
        }
    }
}
