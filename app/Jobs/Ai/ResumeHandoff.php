<?php

declare(strict_types=1);

namespace App\Jobs\Ai;

use App\Domain\Ai\Pipeline\RouteExecutor;
use App\Domain\Ai\Pipeline\TicketlessSweep;
use App\Domain\Conversations\Inbound\MessageTurnLock;
use App\Support\Tenancy\TenantAware;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Carries out a handoff that was DECIDED and never happened (Doc 09 FR-07/FR-12/FR-13).
 *
 * The classify decision row is written first and the route runs after it. When the route
 * crashed there (or its worker died), the job's retry found "already decided" and stopped:
 * the decision says "hand off", and the conversation has no ticket. TicketlessSweep finds
 * that pair and queues this job.
 *
 * NOTHING IS DECIDED AGAIN. The stored decision — its route, its language, its
 * classification — goes to the SAME RouteExecutor the first attempt used:
 *
 *   handoff_path    → HandoffDecision      (ticket key `handoff:<decision>`)
 *   bypass_handoff  → HandoffDecision      (the same key; reason from the stored error)
 *   rg_override     → RgOverride           (ticket key `rg:<decision>`; the operator's
 *                                            template, byte for byte — N-10 — and the RG
 *                                            routing reasons — N-11. No model is asked.)
 *
 * SAFE TO RUN TWICE (C-09): it runs under the message's turn lock, and inside the lock it
 * looks again — a conversation that has a ticket by now, or an answer, is left alone. Each route writes
 * its ticket, its message to the customer and its rows in ONE transaction under the keys
 * above, so a second crash leaves nothing behind and a third run starts clean.
 */
final class ResumeHandoff implements ShouldQueue
{
    use Queueable, TenantAware;

    /** The routes that end in a ticket. Every other decision needs none, or is a chatbot turn. */
    public const ROUTES = ['handoff_path', 'bypass_handoff', 'rg_override'];

    public int $tries = 3;

    public function __construct(public readonly string $decisionId)
    {
        $this->captureTenant();
        $this->onQueue('ai');
    }

    public function handle(RouteExecutor $executor): void
    {
        /** @var object{conversation_id: ?string, message_id: ?string, action: ?string, language: ?string, error_category: ?string, response_payload: ?string}|null $decision */
        $decision = DB::table('ai_decisions')->where('id', $this->decisionId)->where('task', 'classify_message')->first();

        if ($decision === null || $decision->conversation_id === null || $decision->message_id === null || ! in_array($decision->action, self::ROUTES, true)) {
            return;
        }

        $conversationId = $decision->conversation_id;
        $messageId = $decision->message_id;

        $ran = MessageTurnLock::run($messageId, function () use ($executor, $decision, $conversationId, $messageId): void {
            // Looked at again HERE, under the lock: a ticket or an answer can have come
            // between the sweep and this job.
            if (! TicketlessSweep::stillWaits($messageId, responsibleGambling: $decision->action === 'rg_override')) {
                return;
            }

            $stored = json_decode((string) $decision->response_payload, true);
            // A handoff decided without a model (AI off, quota): the values the first attempt used.
            $classification = ['intent' => 'other', 'confidence' => 0.0, 'sentiment' => 0, 'urgency' => 2, 'spam' => 0.0, 'rg_risk' => 0.0];
            if (is_array($stored) && is_array($stored['classification'] ?? null)) {
                foreach ($stored['classification'] as $key => $value) {
                    $classification[(string) $key] = $value;
                }
            }

            $route = $decision->action === 'bypass_handoff'
                ? 'bypass_handoff:'.($decision->error_category === 'quota_exhausted' ? 'quota_exhausted' : 'degraded')
                : (string) $decision->action;

            $executor->execute($route, $this->decisionId, $conversationId, $messageId, $decision->language ?? 'en', $classification);
        });

        if (! $ran && $this->job !== null) {
            $this->release(10);
        }
    }
}
