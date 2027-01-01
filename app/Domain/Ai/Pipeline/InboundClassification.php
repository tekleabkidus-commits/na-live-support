<?php

declare(strict_types=1);

namespace App\Domain\Ai\Pipeline;

use App\Domain\Ai\DecisionLog\DecisionRecord;
use App\Domain\Ai\DecisionLog\DecisionWriter;
use App\Domain\Ai\Media\AttachmentText;
use App\Domain\Ai\Orchestrator\AiOrchestrator;
use App\Domain\Ai\Providers\AllProvidersExhausted;
use App\Domain\Ai\Quota\AiQuotaExhausted;
use App\Domain\Ai\Rg\RgClassifier;
use App\Domain\Conversations\Inbound\CustomerBurst;
use App\Domain\Conversations\Inbound\SelfService;
use App\Domain\Conversations\Messages\LanguageDetector;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Uid\UuidV7;

/**
 * FR-05/FR-06/FR-07 + EC-01: the per-inbound-message classification stage —
 * a SUBSCRIBER to message.received (Doc 04's FR-10 step-6 fan-out contract:
 * persistence FIRST, AI after — NFR-02's ordering is the architecture, not
 * a promise), on the BATCH TAIL (Doc 04 EC-01, CustomerBurst: ten rapid
 * messages, ONE classification covering the burst). The 2 s wait is the
 * queued consumer's, ClassifyInboundMessage.
 *
 * Output: an ai_decisions row (the product's memory — Copilot context reads
 * it, FR-11's simulation replays it) carrying intent/confidence/rg_risk +
 * the FR-07 route in `action`. EXECUTION of the route lands with its owner:
 * rg_override at step 7, chatbot_turn/handoff at step 9 — the executor seam
 * below is consulted so those steps ATTACH rather than rewire.
 */
final class InboundClassification
{
    public const TEMPLATE = <<<'TPL'
        You are a message classifier for a betting-operator customer support platform. Classify the CUSTOMER BURST below. Return ONLY a JSON object, no prose, no fences:
        {"intent": one of ["deposits","withdrawals","bonuses","verification","technical","betting_rules","complaint","rg_risk","spam","other"], "sentiment": integer -2..2, "urgency": integer 0..3, "spam": number 0..1, "rg_risk": number 0..1}
        rg_risk scores gambling-harm signals (distress about losses, chasing losses, cannot stop, self-exclusion); service complaints are not risk.
        TPL;

    /** The intents of a money or policy question (BR-02): one list for the chatbot and Copilot. */
    public const MONEY_INTENTS = ['deposits', 'withdrawals', 'bonuses', 'betting_rules'];

    public function __construct(
        private readonly CustomerBurst $bursts,
        private readonly LanguageDetector $language,
        private readonly AiOrchestrator $orchestrator,
        private readonly RgClassifier $rg,
        private readonly TurnDecision $decide,
        private readonly Thresholds $thresholds,
        private readonly DecisionWriter $decisions,
        private readonly RouteExecutor $executor,
    ) {}

    /**
     * @return string|null the decision id, or null when this message is not
     *                     the batch tail (a newer customer message carries it)
     */
    public function classify(string $messageId): ?string
    {
        return $this->run($messageId, executeRoute: true);
    }

    /**
     * PACKET P-CLS (S12 batch D, countersigned at the close-out recount): the
     * classify-ONLY door for Doc 12's run-AI-task classify_refresh. The SAME
     * burst assembly, template, normalize + two-stage RG confirmation and the
     * SAME DecisionRecord write — so the FR-02 `ai.*` condition facts (which
     * read the latest classify_message decision row for the message) refresh
     * from a REAL row — and NO RouteExecutor call: a rule asking for a refresh
     * never re-runs a chatbot turn, an RG override or a handoff. The row records
     * action `copilot_context` (the catalog's own "no act" verb) under surface
     * `chatbot` (ruled: the row is what the facts read; an automation surface
     * would fork the source for a counting convenience — Doc 15's separate-
     * counting reopener is filed in ANSWERS). A quota/provider refusal answers
     * null — nothing to refresh, no fallback handoff recorded or executed.
     */
    public function classifyOnly(string $messageId): ?string
    {
        return $this->run($messageId, executeRoute: false);
    }

    private function run(string $messageId, bool $executeRoute): ?string
    {
        /** @var object{conversation_id: string, direction: string, author_type: string, quarantined: bool, language: ?string, body: ?string, author_id: ?string}|null $message */
        $message = DB::table('messages')->where('id', $messageId)->first();
        // Doc 09 §4.2: the pipeline runs "per inbound CUSTOMER message". What the account owner
        // types on the phone is also direction=in, but it is a staff reply (Doc 05 FR-11/BR-03):
        // it is never classified, answered or handed over.
        if ($message === null || $message->direction !== 'in' || $message->author_type !== 'customer' || $message->quarantined) {
            return null;
        }

        // EC-01: a message steps aside only for a NEWER customer message, whose
        // burst carries its text. A refresh (P-CLS) was asked for THIS message
        // and answers nobody, so it has nothing to step aside for.
        if ($executeRoute && $this->bursts->isSuperseded($messageId)) {
            return null;
        }

        /** @var object{channel: string, channel_ref_id: ?string}|null $conversation */
        $conversation = DB::table('conversations')->where('id', $message->conversation_id)->first();
        if ($conversation === null) {
            return null;
        }

        // The answer to a form question or a comment on a survey: the channel's self-service has it,
        // so nobody else answers. Only a gambling-harm override goes on (FR-13, "even mid-form").
        $answeredElsewhere = SelfService::markOf($messageId) !== null;

        // FR-05: what was read from the files stands beside what was typed.
        $said = $this->bursts->messages($messageId);
        $burst = implode("\n", array_filter(array_map(AttachmentText::of(...), $said), static fn (string $text): bool => $text !== ''));
        $language = $message->language !== null && $message->language !== ''
            ? $message->language
            : ($this->language->detect($message->body) ?? 'en');

        // Only files, and nobody knows what is in them: there is nothing to classify or to answer, so no model is
        // asked (it could only invent). A person looks at the file (FR-19b, N-07).
        if (array_filter($said, AttachmentText::hasUnread(...)) !== [] && array_filter($said, AttachmentText::saysSomething(...)) === []) {
            return $executeRoute ? $this->toAPerson('handoff_path', null, $message, $conversation, $messageId, $language, $answeredElsewhere) : null;
        }

        $started = microtime(true);
        try {
            $result = $this->orchestrator->execute('classify_message', [
                ['role' => 'system', 'content' => self::TEMPLATE],
                ['role' => 'user', 'content' => $burst],
            ]);
        } catch (AiQuotaExhausted|AllProvidersExhausted $refused) {
            // EC-12 / FS-01 AT THE CLASSIFY STAGE: the gate (or a dead chain)
            // refused before any model call — the customer still goes
            // STRAIGHT TO A HUMAN within this turn, never stranded on a
            // failed job (the first ChatbotTurnTest draft proved this gap).
            if (! $executeRoute) {
                return null; // P-CLS: a refresh has nothing to hand off — no fallback row, no route
            }
            $reason = $refused instanceof AiQuotaExhausted ? 'quota_exhausted' : 'degraded';

            return $this->toAPerson('bypass_handoff:'.$reason, $reason === 'quota_exhausted' ? 'quota_exhausted' : 'provider_error', $message, $conversation, $messageId, $language, $answeredElsewhere);
        }

        $decoded = json_decode((string) $result['response']->content, true);
        $classification = $this->normalize(is_array($decoded) ? $decoded : []);

        // T-06's two-stage RG confirmation (precision-first, NFR-07).
        $rg = $this->rg->confirm($burst, $classification['rg_risk']);
        $classification['rg_risk'] = $rg['rg_risk'];

        $route = $this->decide->decide(
            $message->conversation_id,
            $conversation->channel,
            $conversation->channel_ref_id,
            $classification['rg_risk'],
        );
        if ($answeredElsewhere && $route !== 'rg_override') {
            $route = 'copilot_context';
        }

        $decisionId = (string) new UuidV7;
        $this->decisions->record(new DecisionRecord(
            id: $decisionId,
            surface: 'chatbot',
            task: 'classify_message',
            provider: $result['provider'],
            model: $result['model'],
            layerHashes: ['immutable' => \App\Domain\Ai\Prompt\ImmutableLayer::hash(), 'task_template' => hash('sha256', self::TEMPLATE)],
            conversationId: $message->conversation_id,
            customerId: $message->author_id,
            messageId: $messageId,
            endpointRef: $conversation->channel_ref_id,
            language: $language,
            intent: $classification['intent'],
            confidence: $classification['confidence'],
            action: $executeRoute ? $route : 'copilot_context',
            rgRisk: $classification['rg_risk'],
            tokensIn: $result['response']->tokensIn + $rg['tokens_in'],
            tokensOut: $result['response']->tokensOut + $rg['tokens_out'],
            latencyMs: (int) round((microtime(true) - $started) * 1000),
            requestPayload: ['burst' => $burst] + ($executeRoute ? [] : ['refresh' => 'automation']),
            // The RoutePolicy outcome under the thresholds IN FORCE — AC-03's
            // replay anchor: the simulation recomputes exactly this.
            responsePayload: ['classification' => $classification, 'policy' => RoutePolicy::outcomeFor(
                $classification['confidence'],
                $classification['rg_risk'],
                $classification['spam'],
                [
                    'rg_min' => $this->thresholds->value('rg_min', $conversation->channel_ref_id),
                    'spam_min' => $this->thresholds->value('spam_min', $conversation->channel_ref_id),
                    'handoff_below' => $this->thresholds->value('handoff_below', $conversation->channel_ref_id),
                    'auto_resolve_min' => $this->thresholds->value('auto_resolve_min', $conversation->channel_ref_id),
                ],
            )],
        ));
        if ($executeRoute && $route === 'rg_override') {
            // This row is what a retry and the sweep read to finish a stopped override (FR-13), so
            // it is stored before the override starts, not by a job of its own that can be lost.
            $this->decisions->flushSync();
        } else {
            $this->decisions->flush();
        }

        // The route EXECUTES through the seam its owning step implements
        // (step 7: rg_override; step 9: chatbot_turn + handoff_path;
        // copilot_context needs no act — the decision row IS the delivery).
        if ($executeRoute) {
            $this->executor->execute($route, $decisionId, $message->conversation_id, $messageId, $language, $classification);
        }

        return $decisionId;
    }

    /**
     * Straight to a person, without a model. The rule TurnDecision keeps for a working AI holds here too: an open
     * ticket means a human owns this conversation, so there is nobody to hand it to
     * (BR-05). Without it every further message died on OpenTicketExists — each
     * message, all day, while AI is off (ADR 0026).
     *
     * @param  object{conversation_id: string, author_id: ?string}  $message
     * @param  object{channel: string, channel_ref_id: ?string}  $conversation
     */
    private function toAPerson(string $route, ?string $errorCategory, object $message, object $conversation, string $messageId, string $language, bool $answeredElsewhere): string
    {
        $humanOwnsIt = $answeredElsewhere || $this->decide->decide($message->conversation_id, $conversation->channel, $conversation->channel_ref_id, 0.0) === 'copilot_context';
        $decisionId = (string) new UuidV7;
        $this->decisions->record(new DecisionRecord(
            id: $decisionId, surface: 'chatbot', task: 'classify_message', provider: 'none', model: 'none',
            layerHashes: ['immutable' => \App\Domain\Ai\Prompt\ImmutableLayer::hash()],
            conversationId: $message->conversation_id, customerId: $message->author_id, messageId: $messageId,
            endpointRef: $conversation->channel_ref_id, language: $language, action: $humanOwnsIt ? 'copilot_context' : explode(':', $route)[0],
            errorCategory: $errorCategory,
        ));
        $this->decisions->flush();
        if (! $humanOwnsIt) {
            $this->executor->execute($route, $decisionId, $message->conversation_id, $messageId, $language, ['intent' => 'other', 'confidence' => 0.0, 'sentiment' => 0, 'urgency' => 2, 'spam' => 0.0, 'rg_risk' => 0.0]);
        }

        return $decisionId;
    }

    /**
     * @param  array<array-key, mixed>  $decoded
     * @return array{intent: string, confidence: float, sentiment: int, urgency: int, spam: float, rg_risk: float}
     */
    private function normalize(array $decoded): array
    {
        $intents = ['deposits', 'withdrawals', 'bonuses', 'verification', 'technical', 'betting_rules', 'complaint', 'rg_risk', 'spam', 'other'];
        $intent = is_string($decoded['intent'] ?? null) && in_array($decoded['intent'], $intents, true) ? $decoded['intent'] : 'other';

        $number = static fn (mixed $value, float $default = 0.0): float => is_numeric($value) ? (float) $value : $default;

        return [
            'intent' => $intent,
            'confidence' => max(0.0, min(1.0, $number($decoded['confidence'] ?? 0.7, 0.7))),
            'sentiment' => (int) max(-2, min(2, $number($decoded['sentiment'] ?? 0))),
            'urgency' => (int) max(0, min(3, $number($decoded['urgency'] ?? 0))),
            'spam' => max(0.0, min(1.0, $number($decoded['spam'] ?? 0))),
            'rg_risk' => max(0.0, min(1.0, $number($decoded['rg_risk'] ?? 0))),
        ];
    }
}
