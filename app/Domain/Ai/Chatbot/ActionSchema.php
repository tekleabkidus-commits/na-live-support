<?php

declare(strict_types=1);

namespace App\Domain\Ai\Chatbot;

/**
 * THE CLOSED ACTION ENUM's validator (Doc 09 FR-08, T-03, EC-05; the
 * injection blast-radius bound — sabotage #2's subject).
 *
 * The model's output is untrusted text. This validator is the ONLY door from
 * that text to platform behavior: an action outside the enum, malformed
 * JSON, a missing required field, or an `answer` without a citation (BR-02,
 * AC-02 — schema-ENFORCED, not convention) is DISCARDED — never executed.
 * EC-05's protocol (single repair retry, then handoff invalid_action, both
 * logged) is the caller's; this class answers valid-or-why.
 *
 * The tool surface is CLOSED (T-03): there are exactly five actions in v1
 * and no other capability, whatever the model claims.
 */
final class ActionSchema
{
    public const ACTIONS = ['answer', 'run_form', 'continue_flow', 'handoff', 'resolve'];

    /** Closed handoff reason categories (FR-12/EC-04/EC-05/EC-11 + [D11] contract). */
    public const HANDOFF_REASONS = [
        'low_confidence', 'customer_request', 'blocked_intent', 'form_route',
        'no_grounding', 'message_limit', 'post_resolution_loop', 'invalid_action',
        'blocked_topic_persistence', 'unsupported_language', 'provider_refusal',
        'rg_risk', 'quota_exhausted', 'degraded',
    ];

    /**
     * @param  mixed  $decoded  the model's decoded output (untrusted)
     * @param  list<string>|null  $allowedCitationRefs  when given (any retrieval
     *                                                  ran, even empty), an answer's citations must RESOLVE to this
     *                                                  set — AC-02's "valid citation" is set membership, not shape:
     *                                                  the first LIVE nightly run proved a model will INVENT a
     *                                                  citation to launder an ungrounded answer, and shape-only
     *                                                  validation waved it through. null = no retrieval context
     *                                                  (non-answer tasks).
     * @param  bool  $aboutMoney  the customer's message is classified as a money or policy matter
     *                            (InboundClassification::MONEY_INTENTS): a `resolve` names no source,
     *                            so BR-02 leaves only a cited answer or a hand-over
     */
    public function validate(mixed $decoded, ?array $allowedCitationRefs = null, bool $aboutMoney = false): ValidatedAction|DiscardedAction
    {
        if (! is_array($decoded)) {
            return new DiscardedAction('malformed', 'output is not a JSON object');
        }

        /** @var array<string, mixed> $data honestly narrowed: string keys only */
        $data = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key)) {
                $data[$key] = $value;
            }
        }

        $action = $data['action'] ?? null;
        if (! is_string($action) || ! in_array($action, self::ACTIONS, true)) {
            return new DiscardedAction('out_of_enum', 'action outside the closed enum');
        }

        $problem = match ($action) {
            'answer' => $this->validateAnswer($data, $allowedCitationRefs),
            'run_form' => $this->requireNonEmptyString($data, 'form_id', 'run_form requires form_id'),
            'continue_flow' => $this->requireNonEmptyString($data, 'state', 'continue_flow requires state'),
            'handoff' => $this->validateHandoff($data),
            'resolve' => $this->validateResolve($data, $aboutMoney),
        };

        if ($problem !== null) {
            return new DiscardedAction('missing_field', $problem);
        }

        return new ValidatedAction($action, $data);
    }

    /** @param array<string, mixed> $data */
    private function requireNonEmptyString(array $data, string $field, string $problem): ?string
    {
        $value = $data[$field] ?? null;

        return is_string($value) && trim($value) !== '' ? null : $problem;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>|null  $allowedCitationRefs
     */
    private function validateAnswer(array $data, ?array $allowedCitationRefs = null): ?string
    {
        if ($this->requireNonEmptyString($data, 'text', 'answer requires text') !== null) {
            return 'answer requires text';
        }

        // BR-02/AC-02: >=1 valid citation, SCHEMA-enforced. "The model
        // probably knows" is never sufficient in a money domain — an
        // uncited answer is not an answer, it is a handoff waiting to
        // happen, and the CALLER maps this discard to no_grounding.
        $citations = $data['citations'] ?? null;
        if (! is_array($citations) || $citations === []) {
            return 'answer requires >=1 citation (BR-02)';
        }
        foreach ($citations as $citation) {
            if (! is_string($citation) || trim($citation) === '') {
                return 'citations must be non-empty article ids';
            }
            if ($allowedCitationRefs !== null && ! in_array($citation, $allowedCitationRefs, true)) {
                // The invented-citation laundering path the first live
                // nightly run exposed: a citation that resolves to nothing
                // grounds nothing (AC-02's VALID citation = membership).
                return 'citation does not resolve to a retrieved article (BR-02)';
            }
        }

        return null;
    }

    /**
     * BR-02/FR-19b for the other text of the model that a customer reads. Both details say
     * "citation": the caller hands over with no_grounding, as for an uncited answer.
     *
     * @param  array<string, mixed>  $data
     */
    private function validateResolve(array $data, bool $aboutMoney): ?string
    {
        $problem = $this->requireNonEmptyString($data, 'closing_text', 'resolve requires closing_text');
        if ($problem !== null) {
            return $problem;
        }
        if ($aboutMoney) {
            return 'the message is about money or policy: answer with a citation, or handoff (BR-02)';
        }
        if (is_string($data['closing_text'] ?? null) && ClosingText::statesMoreThanAGoodbye($data['closing_text'])) {
            return 'closing_text is a goodbye: a statement about money or a transaction needs an answer with a citation, or handoff (BR-02)';
        }

        return null;
    }

    /** @param array<string, mixed> $data */
    private function validateHandoff(array $data): ?string
    {
        $reason = $data['reason'] ?? null;

        // The STEP 0 capability check saw free-prose reasons; the closed
        // category list is the contract (Q7's reason-category posture).
        if (! is_string($reason) || ! in_array($reason, self::HANDOFF_REASONS, true)) {
            return 'handoff requires a reason from the closed category list';
        }

        return null;
    }
}
