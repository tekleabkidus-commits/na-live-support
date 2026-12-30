<?php

declare(strict_types=1);

namespace App\Jobs\Ai;

use App\Domain\Ai\Chatbot\HandoffDecision;
use App\Domain\Ai\Chatbot\HandoffOvertaken;
use App\Domain\Ai\KillSwitch\WaitingAnswers;
use App\Domain\Conversations\Inbound\MessageTurnLock;
use App\Jobs\OutboxConsumer;
use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Doc 09 FR-18: the chatbot was switched off while its answer waited in the sending line, and the
 * lane worker did not send it. The customer still waits for somebody, so they go where a message
 * that arrives after the switch goes (`handoff_path`): HandoffDecision, with the hand-over text and
 * one ticket.
 *
 * It listens to message.canceled and message.failed and acts only on WaitingAnswers::STOPPED.
 *
 * IT DOES NOTHING when the customer is looked after: the chat has an open ticket, this decision
 * was handed over before, or a person answered (here or on the phone). GAMBLING HELP GOES FIRST
 * (N-11): a chat has one open ticket, and it must be that one. So while the customer's newest message is
 * not decided yet this job waits, and when a later message was decided `rg_override` it leaves
 * the customer to RgOverride. It looks before the summary is written and again right before the ticket.
 *
 * IDEMPOTENT (C-09): under the customer message's turn lock it looks before it acts, and the
 * hand-over writes its ticket, text and rows in one transaction, the ticket under `handoff:<decision>`.
 */
final class HandOverStoppedAnswer extends OutboxConsumer
{
    /** Waiting for a decision is not a failure: two minutes of looks … */
    public int $tries = 12;

    /** … and three real errors, as every consumer. Then failed() says so. */
    public int $maxExceptions = 3;

    private const LOOK_AGAIN_SECONDS = 10;

    private const GO = 'go';

    private const WAIT = 'wait';

    private const DONE = 'done';

    /** The customer's message the answer was for: the decision names it; without that row, the last one before the answer. */
    private const ASKED = <<<'SQL'
        SELECT m.id, m.created_at::text AS written, coalesce(d.language, m.language, 'en') AS language, d.response_payload AS decided, d.id IS NOT NULL AS known
          FROM messages m
          JOIN conversations c ON c.id = m.conversation_id AND c.state = 'active'
          JOIN customers cu ON cu.id = c.customer_id AND NOT cu.blocked
          LEFT JOIN ai_decisions d ON d.id::text = :decision AND d.conversation_id = m.conversation_id
         WHERE m.conversation_id = :conversation AND m.direction = 'in' AND m.author_type = 'customer'
           AND NOT m.quarantined AND m.deleted_at IS NULL
           AND m.created_at > now() - interval '25 hours' AND m.created_at <= CAST(:answered AS timestamptz)
           AND (d.message_id IS NULL OR d.message_id = m.id)
         ORDER BY m.created_at DESC, m.id DESC
         LIMIT 1
        SQL;

    private const LOOKED_AFTER = <<<'SQL'
        SELECT EXISTS (SELECT 1 FROM tickets t WHERE t.conversation_id = :conversation
                          AND (t.status IN ('new', 'open', 'pending_customer', 'pending_internal', 'escalated') OR t.idempotency_key = :key))
            OR EXISTS (SELECT 1 FROM messages a WHERE a.conversation_id = :conversation AND a.created_at > CAST(:written AS timestamptz)
                          AND a.author_type = 'agent' AND a.kind <> 'note' AND NOT a.is_internal AND a.deleted_at IS NULL)
            OR EXISTS (SELECT 1 FROM ai_decisions r WHERE r.conversation_id = :conversation AND r.task = 'classify_message'
                          AND r.action = 'rg_override' AND r.created_at > CAST(:written AS timestamptz)) AS yes
        SQL;

    /**
     * The customer wrote again and the door has not decided about it: it can be about gambling.
     * Without the decision's row (it can be late) nobody knows which message the answer was for, so for
     * a minute an undecided one counts as well when it is the message we found.
     */
    private const UNDECIDED = <<<'SQL'
        SELECT 1
          FROM (SELECT n.id, n.created_at FROM messages n
                 WHERE n.conversation_id = :conversation AND n.direction = 'in' AND n.author_type = 'customer'
                   AND NOT n.quarantined AND n.deleted_at IS NULL
                   AND (n.created_at > CAST(:written AS timestamptz)
                        OR (NOT CAST(:known AS boolean) AND n.created_at = CAST(:written AS timestamptz) AND n.created_at > now() - interval '60 seconds'))
                 ORDER BY n.created_at DESC, n.id DESC LIMIT 1) n
         WHERE NOT EXISTS (SELECT 1 FROM ai_decisions d WHERE d.message_id = n.id AND d.task = 'classify_message'
                              AND d.request_payload->'refresh' IS NULL AND d.created_at > n.created_at - interval '5 minutes')
        SQL;

    public function handle(HandoffDecision $handoffs, WaitingAnswers $answers): void
    {
        /** @var string|null $payload */
        $payload = DB::table('events')->where('id', $this->eventId)->value('payload');
        $event = json_decode((string) $payload, true);
        if (! is_array($event) || ($event['reason'] ?? null) !== WaitingAnswers::STOPPED || ! is_string($event['message_id'] ?? null)) {
            return;
        }

        $answer = Message::query()->find($event['message_id']);
        $decisionId = $answer instanceof Message ? $answers->decisionOf($answer) : null;
        if (! $answer instanceof Message || $decisionId === null) {
            return;
        }

        $conversationId = (string) $answer->conversation_id;
        /** @var object{id: string, written: string, language: string, decided: ?string, known: bool}|null $asked */
        $asked = DB::selectOne(self::ASKED, ['decision' => $decisionId, 'conversation' => $conversationId, 'answered' => $answer->getRawOriginal('created_at')]);
        if ($asked === null) {
            return; // the chat is closed or blocked, or this is an old story
        }

        $waits = false;
        $ran = MessageTurnLock::run($asked->id, function () use ($handoffs, $decisionId, $conversationId, $asked, &$waits): void {
            $look = $this->look($conversationId, $decisionId, $asked);
            if ($look !== self::GO) {
                $waits = $look === self::WAIT;

                return;
            }

            // Without the stored decision: the values of a hand-over that no model looked at.
            $classification = ['intent' => 'other', 'confidence' => 0.0, 'sentiment' => 0, 'urgency' => 2, 'spam' => 0.0, 'rg_risk' => 0.0];
            $decided = json_decode((string) $asked->decided, true);
            if (is_array($decided) && is_array($decided['classification'] ?? null)) {
                foreach ($decided['classification'] as $key => $value) {
                    $classification[(string) $key] = $value;
                }
            }

            try {
                // The door's handoff_path (RouteDispatcher), with a second look after the summary.
                $handoffs->handoff('low_confidence', $decisionId, Conversation::query()->findOrFail($conversationId), $asked->id, $asked->language, $classification,
                    beforeTheTicket: fn () => $this->look($conversationId, $decisionId, $asked) === self::GO ? null : throw new HandoffOvertaken);
            } catch (HandoffOvertaken) {
                $waits = true;
            }
        });

        if (($waits || ! $ran) && $this->job !== null) {
            $this->release(self::LOOK_AGAIN_SECONDS);
        }
    }

    /** @param  object{id: string, written: string, language: string, decided: ?string, known: bool}  $asked */
    private function look(string $conversationId, string $decisionId, object $asked): string
    {
        /** @var object{yes: bool} $lookedAfter */
        $lookedAfter = DB::selectOne(self::LOOKED_AFTER, ['conversation' => $conversationId, 'key' => 'handoff:'.$decisionId, 'written' => $asked->written]);
        if ($lookedAfter->yes) {
            return self::DONE;
        }

        $undecided = DB::select(self::UNDECIDED, ['conversation' => $conversationId, 'written' => $asked->written, 'known' => $asked->known ? 'true' : 'false']);

        return $undecided === [] ? self::GO : self::WAIT;
    }

    /**
     * After the last try. The queue calls this with no company bound, so the line names it (C-14).
     * Of the error only its class: its message can hold what the customer wrote. The chat itself
     * stands in ops:doctor's line about customers without a ticket.
     */
    public function failed(?Throwable $e): void
    {
        Log::error('ai.handoff.not_carried_out', [
            'tenant_id' => $this->tenantId, 'correlation_id' => $this->correlationId,
            'event_id' => $this->eventId, 'cause' => $e === null ? 'unknown' : $e::class,
        ]);
    }

    protected function queueFamily(): string
    {
        return 'ai';
    }
}
