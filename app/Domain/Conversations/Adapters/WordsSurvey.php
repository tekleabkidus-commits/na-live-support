<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Adapters;

use App\Models\Conversation;

/**
 * Capability extension (ADR 0082): a channel that asks the satisfaction survey in its own words and
 * its own shape (Doc 05 FR-28 `resolved_csat`, Doc 12 FR-25 "inline buttons / numbered text per mode").
 * Without it SurveyArmer sends the platform's text and the channel's client draws the scores.
 */
interface WordsSurvey extends TakesSurveyScore
{
    /**
     * @param  string  $token  the survey's token (SEC-05); the answer must bring it back
     * @return array{body: string, meta: array<string, mixed>}|null null: do not ask here now
     */
    public function surveyPrompt(Conversation $conversation, string $token): ?array;
}
