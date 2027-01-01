<?php

declare(strict_types=1);

namespace App\Domain\Ai\Privacy;

use App\Domain\Privacy\Erasure\ErasureScope;
use App\Domain\Privacy\Erasure\TableErasure;
use App\Domain\Privacy\Erasure\TableStep;

/** What the AI was given and what it answered. That a decision was made, by which model and at what cost, stays. */
final class EraseAiRecords extends TableErasure
{
    public function stage(): string
    {
        return 'ai';
    }

    protected function steps(ErasureScope $scope): array
    {
        $whose = implode(' OR ', array_filter([$scope->conversations('x.conversation_id'), $scope->tickets('x.ticket_id'), $scope->full() ? $scope->customers('x.customer_id') : null]));

        return [
            new TableStep('ai_texts', 'ai_decisions', "({$whose}) AND {$scope->notHeld('x.conversation_id', 'x.ticket_id')} AND (x.request_payload IS NOT NULL OR x.response_payload IS NOT NULL OR x.outcome_meta IS NOT NULL OR x.payload_hash IS NOT NULL) AND {$scope->until('x.created_at')}",
                'request_payload = NULL, response_payload = NULL, outcome_meta = NULL, payload_hash = NULL, payloads_reduced_at = coalesce(y.payloads_reduced_at, now())'),
        ];
    }
}
