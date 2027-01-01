<?php

declare(strict_types=1);

namespace App\Domain\Ai\Pipeline;

use App\Domain\Ai\Rg\RgLanding;
use App\Domain\Conversations\Inbound\CustomerBurst;
use App\Jobs\Ai\ClassifyInboundMessage;
use App\Jobs\Ai\ResumeHandoff;
use App\Jobs\Tickets\TicketReopenConsumer;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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
 *   old, that no person has in a ticket (TICKET_FOR_IT), and
 *
 *   (a) that has no classify decision and no reply after it
 *       → ClassifyInboundMessage for its own `message.received` event: the door itself.
 *         AI on and the chatbot allowed here: the door answers and makes NO ticket.
 *         AI off, or not allowed: the door hands off, which makes the ticket.
 *   (b) whose classify decision says "hand off" (handoff_path, bypass_handoff)
 *       → ResumeHandoff: the decided route, run again by its own executor.
 *   In both cases only when NOBODY ANSWERED after the message: not the AI, not an agent,
 *   not the account owner on the phone (see ANSWERED).
 *
 * AND, FIRST OF ALL, a decided responsible-gambling override that is not finished (Doc 09 FR-13,
 * "regardless of all other state"): the same window, active conversation and customer, but asked
 * about ITS message, not the newest one, and about its own flag and ticket (RgLanding), not about
 * "any ticket" or "any answer" (N-11) → ResumeHandoff.
 *
 * A CUSTOMER WHO COMES BACK: the chat had a ticket, and it ended before the message. Then two jobs
 * look at a message: TicketReopenConsumer (Doc 06 BR-05: reopen beats duplicate) and, 3 seconds later,
 * the door, which hands over when no ticket is open by then. The sweep sends the same two, apart, with
 * the same 3 seconds: one that fails does not stop the other. TicketReopenConsumer alone decides
 * what becomes of the old ticket.
 *
 * WHAT IT LEAVES (the first two do not hold for the RG override above; its flag never waits, its
 * ticket waits while the chat has another open one):
 *   - a conversation with an open ticket, or with one that ended after the message (TICKET_FOR_IT):
 *     a person had the message;
 *   - a message somebody answered. The AI's decision rows are written by a job of their
 *     own (PersistAiDecisions), which can be lost like any other (an rg_override is stored
 *     at once); a reply after the message proves the door was used, so the AI never
 *     answers one message twice;
 *   - a message older than 24 hours: the first run must not open tickets for old chats;
 *   - a command or a menu press that the channel's self-service answered (SelfService). One whose
 *     answer was lost goes through the door too, and the door gives it back to the self-service.
 *
 * SAFE TO RUN TWICE (C-09). The sweep writes nothing itself. The jobs look again (stillWaits),
 * the two AI jobs under the message's turn lock, and change nothing when the message is decided or
 * answered; a job that makes or opens a ticket also not when it has one. For an RG override neither stops the job; there
 * RgLanding, asked under a lock, makes a copy harmless. A message rests after it was sent through (10
 * minutes, then longer, at most MAX_SENDS_PER_MESSAGE times a day), so a slow queue is
 * not filled with copies; that memory is a cache entry and may be lost — the jobs are
 * what makes a copy harmless.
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
        SQL;

    private const CANDIDATES = <<<'SQL'
        SELECT c.id AS conversation_id, m.id AS message_id, d.id AS decision_id, e.id AS event_id,
               EXISTS (SELECT 1 FROM tickets k WHERE k.conversation_id = c.id) AS came_back
          FROM conversations c
          JOIN customers cu ON cu.id = c.customer_id AND NOT cu.blocked
          JOIN LATERAL (
                SELECT x.id, x.created_at
                  FROM messages x
                 WHERE x.conversation_id = c.id
                   AND x.created_at > now() - make_interval(hours => :hours)
                   AND x.direction = 'in' AND x.author_type = 'customer' AND NOT x.quarantined
                   AND x.deleted_at IS NULL
                   AND (x.channel_meta->'self_service' IS NULL OR x.channel_meta->'self_service'->>'done' IS NULL)
                 ORDER BY x.created_at DESC, x.id DESC
                 LIMIT 1) m ON true
          LEFT JOIN LATERAL (
                SELECT x.id, x.action
                  FROM ai_decisions x
                 WHERE x.conversation_id = c.id AND x.message_id = m.id AND x.task = 'classify_message'
                   AND x.created_at > m.created_at - interval '5 minutes'
                   AND x.request_payload->'refresh' IS NULL
                 ORDER BY x.created_at, x.id
                 LIMIT 1) d ON true
          LEFT JOIN LATERAL (
                SELECT x.id
                  FROM events x
                 WHERE (d.id IS NULL OR d.action IN ('handoff_path', 'bypass_handoff') AND EXISTS (SELECT 1 FROM tickets k WHERE k.conversation_id = c.id))
                   AND x.name = 'message.received'
                   AND x.occurred_at > m.created_at - interval '5 minutes' AND x.occurred_at < m.created_at + interval '1 hour'
                   AND x.payload->>'message_id' = m.id::text
                 LIMIT 1) e ON true
         WHERE c.state = 'active'
           AND c.last_customer_message_at > now() - make_interval(hours => :hours)
           AND m.created_at < now() - make_interval(secs => :seconds)
           AND NOT (%2$s)
           AND CASE WHEN d.action = 'rg_override' THEN false
                    WHEN d.id IS NOT NULL THEN d.action IN ('handoff_path', 'bypass_handoff') AND NOT (%1$s)
                    ELSE e.id IS NOT NULL AND NOT (%1$s)
               END
         ORDER BY m.created_at, m.id
         LIMIT :limit
        SQL;

    /**
     * Decided responsible-gambling overrides whose flag or ticket is missing (%1$s, %2$s: RgLanding).
     * A missing flag is taken whatever the chat holds. A missing ticket waits while the chat's one
     * ticket slot is held by an open ticket: a try could change nothing then, and would use up the
     * tries of the day.
     */
    private const UNFINISHED_RG = <<<'SQL'
        SELECT c.id AS conversation_id, m.id AS message_id, d.id AS decision_id, NULL AS event_id, false AS came_back
          FROM conversations c
          JOIN customers cu ON cu.id = c.customer_id AND NOT cu.blocked
          JOIN ai_decisions d ON d.conversation_id = c.id AND d.task = 'classify_message' AND d.action = 'rg_override'
                             AND d.created_at > now() - make_interval(hours => :hours)
                             AND d.request_payload->'refresh' IS NULL
          JOIN messages m ON m.id = d.message_id AND m.created_at > now() - make_interval(hours => :hours)
                         AND m.created_at < now() - make_interval(secs => :seconds)
                         AND NOT m.quarantined
         WHERE c.state = 'active'
           AND c.last_customer_message_at > now() - make_interval(hours => :hours)
           AND (NOT (%1$s) OR (NOT %2$s AND NOT EXISTS (
                    SELECT 1 FROM tickets o
                     WHERE o.id = c.open_ticket_id AND o.status IN ('new', 'open', 'pending_customer', 'pending_internal', 'escalated'))))
         ORDER BY m.created_at, m.id
         LIMIT :limit
        SQL;

    /**
     * "Somebody answered after this message" — the AI, an agent in the inbox, or the
     * account owner typing on the phone (that one is stored as an INBOUND row with the
     * author `agent`). Notes are not answers. The notice "this kind of message is not
     * supported" is not an answer either.
     *
     * Wants the aliases `c` (conversation: id) and `m` (message: created_at). %s: whose messages sent out count.
     */
    private const ANSWERED = <<<'SQL'
        EXISTS (
            SELECT 1 FROM messages a
             WHERE a.conversation_id = c.id AND a.created_at > m.created_at
               AND a.kind <> 'note' AND NOT a.is_internal AND a.deleted_at IS NULL
               AND ((a.direction = 'out' AND a.author_type IN (%s)
                     AND coalesce(a.client_idempotency_key, '') NOT LIKE 'unsupported:%%')
                 OR (a.direction = 'in' AND a.author_type = 'agent')))
        SQL;

    /**
     * "A person has this message in a ticket": the chat has an open one, or one that ended after the message. The time a
     * closed ticket was RESOLVED counts: the automatic close comes days later. An ended ticket without its time hides the message.
     * A split (FR-21, Ticket::isSplit) is not the chat's own ticket, unless it holds the chat's ticket slot. A ticket that a
     * merge of two customers marked as linked work (Doc 08 FR-12) is still its own chat's.
     *
     * Wants the aliases `c` (conversation: id, open_ticket_id) and `m` (message: created_at). %s: when an open ticket "ends".
     */
    private const TICKET_FOR_IT = <<<'SQL'
        EXISTS (
            SELECT 1 FROM tickets k
             WHERE k.conversation_id = c.id AND (NOT (k.linked_work AND k.origin_ticket_id IS NOT NULL) OR k.id = c.open_ticket_id)
               AND coalesce(CASE k.status WHEN 'spam' THEN k.spam_marked_at
                                          WHEN 'resolved' THEN k.resolved_at
                                          WHEN 'closed' THEN coalesce(k.resolved_at, k.closed_at)
                                          ELSE %s END, 'infinity') >= m.created_at)
        SQL;

    /** The same question for ONE message, asked by the jobs right before they act (stillWaits). */
    private const STILL_WAITS = <<<'SQL'
        SELECT 1
          FROM messages m
          JOIN conversations c ON c.id = m.conversation_id AND c.state = 'active'
          JOIN customers cu ON cu.id = c.customer_id AND NOT cu.blocked
         WHERE m.id = :message AND m.created_at > now() - interval '25 hours'
           AND NOT m.quarantined
           AND (CAST(:rg AS boolean) OR (m.deleted_at IS NULL AND NOT (%1$s)
                AND NOT (%2$s)))
        SQL;

    /** A message is sent through at most this often in a day; the gap doubles each time. */
    public const MAX_SENDS_PER_MESSAGE = 6;

    /** Rows read in one pass, so that messages that rest do not hide the ones behind them. */
    private const SCAN = 1000;

    public function __construct(private readonly TenantContext $context) {}

    /**
     * One pass for the bound tenant.
     *
     * @return int how many messages were sent through the door (with $dryRun: would be)
     */
    public function sweep(int $limit, bool $dryRun = false): int
    {
        $tenantId = $this->context->tenantId();

        $window = ['hours' => self::NEWER_THAN_HOURS, 'seconds' => self::OLDER_THAN_SECONDS, 'limit' => self::SCAN];
        $window = ['hours' => self::NEWER_THAN_HOURS, 'seconds' => self::OLDER_THAN_SECONDS, 'limit' => self::SCAN];

        // The RG rows are read AND sent before the others are looked for, with a limit of their
        // own: neither list can hold up the other one.
        $sent = 0;
        foreach ([
            sprintf(self::UNFINISHED_RG, RgLanding::FLAG_LANDED, RgLanding::TICKET_SETTLED),
            sprintf(self::CANDIDATES, sprintf(self::ANSWERED, "'ai', 'agent'"), sprintf(self::TICKET_FOR_IT, "'infinity'")),
        ] as $question) {
            /** @var list<object{message_id: string, decision_id: ?string, event_id: ?string, came_back: bool}> $rows */
            $rows = DB::select($question, $window);

            // A dry run counts every message found (it is the number a person wants to see
            // before the first real run), without the limit and without the rests.
            $sent += $dryRun ? count($rows) : $this->send($tenantId, $rows, $limit);
        }

        if ($sent > 0 && ! $dryRun) {
            // Each one is a message whose first job was lost, or whose handoff stopped half-way.
            Log::warning('customer messages that were not handed over were sent through the door again', [
                'metric' => 'conversations.ticketless_swept',
                'count' => $sent,
            ]);
        }

        return $sent;
    }

    /** @param  list<object{message_id: string, decision_id: ?string, event_id: ?string, came_back: bool}>  $rows */
    private function send(string $tenantId, array $rows, int $limit): int
    {
        $sent = 0;

        foreach ($rows as $row) {
            if ($sent >= max(1, $limit)) {
                break;
            }

            if ($this->rests($tenantId, $row->message_id)) {
                continue;
            }

            // The tenant is named, not taken from the air: on the sync driver the job
            // before this one has already come and gone through the context.
            if ($row->decision_id !== null) {
                $job = new ResumeHandoff($row->decision_id);
            } else {
                $job = new ClassifyInboundMessage((string) $row->event_id);
                $job->onlyIfStillWaiting = true;
            }
            $jobs = [$job];

            if ($row->came_back && $row->event_id !== null) {
                $reopen = new TicketReopenConsumer($row->event_id);
                $reopen->onlyIfStillWaiting = true;
                $jobs = [$reopen, $job->delay(CustomerBurst::DEBOUNCE_SECONDS + 1)];
            }

            try {
                foreach ($jobs as $job) {
                    $job->tenantId = $tenantId;
                    dispatch($job);
                }
            } catch (Throwable $e) {
                // The queue did not take it: no rest is noted, the next pass tries again.
                Log::error('ticketless sweep: the queue did not take a message', [
                    'message_id' => $row->message_id,
                    'exception' => $e::class,
                    'message' => $e->getMessage(),
                ]);

                continue;
            }

            $this->noteSent($tenantId, $row->message_id);
            $sent++;
        }

        return $sent;
    }

    /**
     * Asked by the jobs right before they act, by the two AI jobs under the message's turn lock (TicketReopenConsumer
     * needs none: the chat has one slot for an open ticket, and its keys carry the event): is this
     * message still waiting? No — when a person has it in a ticket by now (TICKET_FOR_IT), when somebody answered
     * in the meantime, when the chat is not active or the customer is blocked, when the
     * message was removed.
     *
     * $responsibleGambling: a decided RG override is carried out also after an answer, when the
     * chat has a ticket, or when the customer removed the message (FR-13, N-11); what of it is missing, RgOverride asks itself.
     *
     * $openTicketStops: for ResumeHandoff, which makes a ticket. NOT for ClassifyInboundMessage: a message is looked at for
     * gambling harm beside an open ticket too (FR-13), and the ticket can be the one that TicketReopenConsumer opened
     * 3 seconds before. Without that risk the door answers nothing and makes no second ticket there (TurnDecision).
     *
     * $aiAnswerStops: not for TicketReopenConsumer. When it comes after the door, the AI can have answered already; the
     * old ticket is opened again all the same, as it is without a loss (Doc 06 FR-08).
     */
    public static function stillWaits(string $messageId, bool $responsibleGambling = false, bool $openTicketStops = false, bool $aiAnswerStops = true): bool
    {
        $answered = sprintf(self::ANSWERED, $aiAnswerStops ? "'ai', 'agent'" : "'agent'");
        $ticketForIt = sprintf(self::TICKET_FOR_IT, $openTicketStops ? "'infinity'" : "'-infinity'");

        return DB::select(sprintf(self::STILL_WAITS, $answered, $ticketForIt), ['message' => $messageId, 'rg' => $responsibleGambling ? 'true' : 'false']) !== [];
    }

    /** TICKET_FOR_IT for one message, an open ticket not counted: did a ticket of the chat end after the message? */
    public static function ticketEndedAfter(string $messageId): bool
    {
        return DB::select('SELECT 1 FROM messages m JOIN conversations c ON c.id = m.conversation_id WHERE m.id = ? AND '.sprintf(self::TICKET_FOR_IT, "'-infinity'"), [$messageId]) !== [];
    }

    /**
     * C-07: tenant-prefixed, with a TTL, never the truth. Invalidation: none needed — the
     * entries only space out repeats: 10 minutes after the first send, then 20, 40, … and
     * at most MAX_SENDS_PER_MESSAGE in a day, so a handoff that fails again and again is
     * not run every few minutes for ever. A cache that is away means "send": the jobs
     * look again themselves.
     */
    private function rests(string $tenantId, string $messageId): bool
    {
        try {
            if (Cache::has($this->key($tenantId, $messageId, 'rest'))) {
                return true;
            }

            $sends = Cache::get($this->key($tenantId, $messageId, 'sends'), 0);

            return is_numeric($sends) && (int) $sends >= self::MAX_SENDS_PER_MESSAGE;
        } catch (Throwable) {
            return false;
        }
    }

    private function noteSent(string $tenantId, string $messageId): void
    {
        try {
            $before = Cache::get($this->key($tenantId, $messageId, 'sends'), 0);
            $sends = (is_numeric($before) ? (int) $before : 0) + 1;

            Cache::put($this->key($tenantId, $messageId, 'sends'), $sends, self::NEWER_THAN_HOURS * 3600);
            Cache::put($this->key($tenantId, $messageId, 'rest'), 1, self::RESEND_AFTER_SECONDS * 2 ** ($sends - 1));

            if ($sends === self::MAX_SENDS_PER_MESSAGE) {
                Log::error('ticketless sweep: a message is still not handed over after the last try of the day — a person must look', [
                    'message_id' => $messageId,
                    'sends' => $sends,
                ]);
            }
        } catch (Throwable) {
            // Without the note the next pass sends again; the jobs make that harmless.
        }
    }

    private function key(string $tenantId, string $messageId, string $what): string
    {
        return sprintf('t:%s:ticketless-sweep:%s:%s', $tenantId, $what, $messageId);
    }
}
