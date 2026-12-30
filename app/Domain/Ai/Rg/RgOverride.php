<?php

declare(strict_types=1);

namespace App\Domain\Ai\Rg;

use App\Domain\Ai\Config\ConfigVersions;
use App\Domain\Ai\DecisionLog\DecisionRecord;
use App\Domain\Ai\DecisionLog\DecisionWriter;
use App\Domain\Ai\Pipeline\Thresholds;
use App\Domain\Ai\Prompt\ImmutableLayer;
use App\Domain\Conversations\Outbound\ComposeOutbound;
use App\Domain\Conversations\Storage\OpenTicketExists;
use App\Domain\Customers\Rg\RgFlagService;
use App\Domain\Macros\MacroGuard;
use App\Domain\Tickets\Creation\CreateFromHandoff;
use App\Domain\Tickets\Creation\HandoffPacket;
use App\Models\Conversation;
use App\Support\Events\EventPublisher;
use App\Support\Tenancy\TenantContext;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Uid\UuidV7;

/**
 * FR-13: THE RG OVERRIDE — rg_risk >= rg_min outranks everything (even
 * mid-form; FR-07's decide returns it FIRST). Two steps, each in a transaction
 * of its own, because FR-13 holds "regardless of all other state": nothing
 * that goes wrong with a ticket may take the flag or the template back.
 *
 * STEP 1, the person:
 *   - the flag, through Doc 08's built path — RgFlagService::set(source:
 *     'ai', excerpt MANDATORY, actor NULL by CHECK): the [D09] FR-14 close.
 *     customer.rg_flag.set fires from inside that path, which is how
 *     FR-15's suppression contracts (Doc 12/14 consumers) ENGAGE;
 *   - the OPERATOR-APPROVED TEMPLATE to the customer — BR-03/N-10: this
 *     class holds NO generation dependency (no orchestrator, no provider —
 *     the structural assertion in RgOverrideTest), the body is the
 *     template string BYTE FOR BYTE (AC-04's byte-verify; sabotage #6);
 *   - ai.rg.flagged (FR-21).
 *
 * STEP 2, the ticket:
 *   - the handoff to the RG queue CONTRACT via Doc 06's createFromHandoff
 *     (the FR-11 packet; Doc 11 owns the live queue — [D11]);
 *   - ai.handoff.created and the override's own decision row carrying
 *     ticket_id — T-08's enrichment join key.
 *
 * SAFE TO RUN AGAIN (C-09): each step first asks RgLanding, under a lock on the
 * decision, whether it is done. So a repeat does only what is missing. The
 * repeats come from the classify job's retry and from TicketlessSweep, both
 * through ResumeHandoff.
 *
 * Template source: a published guardrails config (rg_template.<lang>)
 * overrides the platform-seeded lang key (wording is operator content —
 * FR-18; presence is not — BR-05's shape applied to RG: an empty text, or one
 * the send door would refuse, falls back to the seeded one).
 */
final class RgOverride
{
    /** Advisory-lock namespace: "rgov" in ASCII; the second key is the decision. */
    private const LOCK_NAMESPACE = 0x72676F76;

    /** A deadlock or a serialization failure is an accident of the moment: the step runs again. */
    private const ATTEMPTS = 3;

    public function __construct(
        private readonly TenantContext $context,
        private readonly RgFlagService $flags,
        private readonly ComposeOutbound $outbound,
        private readonly CreateFromHandoff $handoff,
        private readonly DecisionWriter $decisions,
        private readonly EventPublisher $events,
        private readonly Thresholds $thresholds,
        private readonly ConfigVersions $configs,
        private readonly RgLanding $landing,
    ) {}

    /** The template the customer will receive, byte for byte (AC-04). */
    public function templateFor(string $language): string
    {
        $guardrails = $this->configs->published('guardrails', 'default');
        if ($guardrails !== null) {
            $decoded = json_decode($guardrails->payload, true);
            $templates = is_array($decoded) && is_array($decoded['rg_template'] ?? null) ? $decoded['rg_template'] : [];
            if (is_string($templates[$language] ?? null) && trim($templates[$language]) !== '') {
                if (MacroGuard::unresolvedIn($templates[$language]) === []) {
                    return $templates[$language];
                }
                // Nobody fills a variable in here, and the send door refuses a text with an open one
                // (Doc 12 FR-15). The customer gets the platform's own approved text, not nothing.
                Log::error('ai.rg.template_has_variables', ['language' => $language]);
            }
        }

        $seeded = __('ai.rg.template', [], $language);

        return is_string($seeded) ? $seeded : (string) __('ai.rg.template', [], 'en');
    }

    /** @param  array<string, mixed>  $classification */
    public function execute(string $classificationDecisionId, string $conversationId, string $messageId, string $language, array $classification): void
    {
        $rgRisk = is_numeric($classification['rg_risk'] ?? null) ? (float) $classification['rg_risk'] : 1.0;

        DB::transaction(function () use ($classificationDecisionId, $conversationId, $messageId, $language, $rgRisk): void {
            $this->lock($classificationDecisionId);
            if (! $this->landing->of($classificationDecisionId, $conversationId)['flag']) {
                $this->flagAndTell($classificationDecisionId, $conversationId, $messageId, $language, $rgRisk);
            }
        }, self::ATTEMPTS);

        try {
            DB::transaction(function () use ($classificationDecisionId, $conversationId, $messageId, $language, $classification, $rgRisk): void {
                $this->lock($classificationDecisionId);
                if (! $this->landing->of($classificationDecisionId, $conversationId)['ticket']) {
                    $this->handOver($classificationDecisionId, $conversationId, $messageId, $language, $classification, $rgRisk);
                }
            }, self::ATTEMPTS);
        } catch (OpenTicketExists) {
            // One open ticket per conversation (Doc 04 BR-05, Doc 06 FR-10): a second one is not
            // made, and the open one is not touched here. Trying again at once changes nothing;
            // the sweep (when it is switched on) tries again once the chat has no open ticket. The line holds no text and no customer.
            Log::error('ai.handoff.not_carried_out', ['decision_id' => $classificationDecisionId, 'cause' => 'open_ticket_exists']);
        }
    }

    private function lock(string $decisionId): void
    {
        DB::select('SELECT pg_advisory_xact_lock(?, hashtext(?))', [self::LOCK_NAMESPACE, $decisionId]);
    }

    private function endpointOf(Conversation $conversation): ?string
    {
        $endpointRef = $conversation->getAttribute('channel_ref_id');

        return is_string($endpointRef) ? $endpointRef : null;
    }

    /**
     * Whose chat is it? An unlink, a merge or its undo can give it to another profile at any moment. So the
     * profile is locked first, and the chat is read again after that. An unlink or an undo that was quicker
     * is seen then; one that comes later has to wait for this lock, and takes the flag along
     * (RgFlagService::carry). A merge takes the flag along too, at its end.
     */
    private function lockOwner(Conversation $conversation): string
    {
        do {
            $customerId = $conversation->getAttribute('customer_id');
            if (! is_string($customerId)) {
                throw new \RuntimeException('conversation without a customer — the RG override cannot flag nobody');
            }
            $this->flags->lockLive($customerId);
            $conversation->refresh();
        } while ($conversation->getAttribute('customer_id') !== $customerId);

        return $customerId;
    }

    private function flagAndTell(string $classificationDecisionId, string $conversationId, string $messageId, string $language, float $rgRisk): void
    {
        $conversation = Conversation::query()->findOrFail($conversationId);
        $customerId = $this->lockOwner($conversation);
        $threshold = $this->thresholds->value('rg_min', $this->endpointOf($conversation));

        // The flag through Doc 08's door — excerpt MANDATORY, actor NULL.
        $historyId = $this->flags->set(
            $customerId,
            sprintf('ai_rg_detection: score %.2f at rg_min %.2f (decision %s)', $rgRisk, $threshold, $classificationDecisionId),
            'ai',
            null,
            ['message_id' => $messageId, 'conversation_id' => $conversationId, 'decision_id' => $classificationDecisionId],
        );

        // The template, byte for byte — never generated (BR-03).
        try {
            $this->outbound->compose($conversation, 'ai', null, 'text', $this->templateFor($language), RgLanding::TEMPLATE_KEY.$classificationDecisionId);
        } catch (DomainException $refused) {
            // The send door refuses before it writes (a chat or a customer blocked in this moment).
            // That is a reason not to send; it is no reason not to flag.
            Log::error('ai.handoff.template_refused', ['decision_id' => $classificationDecisionId, 'cause' => explode(':', $refused->getMessage())[0]]);
        }

        // The decision that raised the flag: the same id the history row's excerpt names.
        $this->events->publish('ai.rg.flagged', [
            'tenant_id' => $this->context->tenantId(),
            'customer_id' => $customerId,
            'conversation_id' => $conversationId,
            'decision_id' => $classificationDecisionId,
            'history_id' => $historyId,
        ]);
    }

    /** @param  array<string, mixed>  $classification */
    private function handOver(string $classificationDecisionId, string $conversationId, string $messageId, string $language, array $classification, float $rgRisk): void
    {
        $conversation = Conversation::query()->findOrFail($conversationId);
        // The specialist reads what really happened: the packet can never be corrected (T-05).
        $told = DB::table('messages')->where('conversation_id', $conversationId)
            ->where('client_idempotency_key', RgLanding::TEMPLATE_KEY.$classificationDecisionId)
            ->whereNotIn('delivery_state', ['failed_final', 'canceled'])->exists()
            ? 'The responsible-gaming template was sent to the customer, not a generated reply.'
            : 'The responsible-gaming template could NOT be sent: the customer has received nothing yet.';

        // The handoff to the RG queue contract (Doc 06's door; Doc 11's queue).
        $ticket = $this->handoff->create($conversation, new HandoffPacket(
            summary: 'The assistant detected responsible-gaming risk signals in this conversation. '.$told.' Routing: the responsible-gaming queue. A specialist should review before any further contact.',
            intent: 'rg_risk',
            confidence: max(0.0, min(1.0, $rgRisk)),
            language: $language,
            sentiment: (string) (is_numeric($classification['sentiment'] ?? null) ? (int) $classification['sentiment'] : 0),
            urgency: (string) (is_numeric($classification['urgency'] ?? null) ? (int) $classification['urgency'] : 3),
            suggestedDepartment: null,
            suggestedPriority: 'urgent',
            suggestedReasons: ['rg_risk', 'rg_queue'],
            kbShown: [],
            transcriptAnchor: ['from_message_id' => $messageId, 'to_message_id' => $messageId],
            formData: null,
        ), RgLanding::TICKET_KEY.$classificationDecisionId);

        // The override's own decision row — ticket_id is T-08's join key.
        $decisionId = (string) new UuidV7;
        $this->decisions->record(new DecisionRecord(
            id: $decisionId,
            surface: 'chatbot',
            task: 'classify_message',
            provider: 'none',
            model: 'none',
            layerHashes: ['immutable' => ImmutableLayer::hash()],
            conversationId: $conversationId,
            ticketId: $ticket->identifier(),
            customerId: $ticket->customer_id,   // the ticket's door locked the chat and read its owner again
            messageId: $messageId,
            endpointRef: $this->endpointOf($conversation),
            language: $language,
            intent: 'rg_risk',
            confidence: $rgRisk,
            action: 'handoff',
            rgRisk: $rgRisk,
            responsePayload: ['rg_override' => true, 'template_language' => $language, 'classification_decision_id' => $classificationDecisionId],
        ));
        $this->decisions->flush();

        $this->events->publish('ai.handoff.created', [
            'tenant_id' => $this->context->tenantId(),
            'conversation_id' => $conversationId,
            'ticket_id' => $ticket->identifier(),
            'decision_id' => $decisionId,
            'reason' => 'rg_risk',
        ]);
    }
}
