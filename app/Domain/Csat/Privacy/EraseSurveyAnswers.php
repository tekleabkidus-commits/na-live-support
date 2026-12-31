<?php

declare(strict_types=1);

namespace App\Domain\Csat\Privacy;

use App\Domain\Privacy\Erasure\ErasureScope;
use App\Domain\Privacy\Erasure\TableErasure;
use App\Domain\Privacy\Erasure\TableStep;

/** The words written with a rating. The number stays, because it is a part of averages; open questions close. */
final class EraseSurveyAnswers extends TableErasure
{
    public function stage(): string
    {
        return 'surveys';
    }

    protected function steps(ErasureScope $scope): array
    {
        $whose = $scope->full() ? "({$scope->customers('s.customer_id')} OR {$scope->conversations('s.conversation_id')} OR {$scope->tickets('s.ticket_id')})" : "({$scope->conversations('s.conversation_id')} OR {$scope->tickets('s.ticket_id')})";

        return [
            new TableStep('survey_comments', 'survey_responses', "x.comment IS NOT NULL AND x.survey_id IN (SELECT s.id FROM surveys s WHERE {$scope->tenant('s')} AND {$whose})", 'comment = NULL'),
            new TableStep('open_surveys', 'surveys', 'x.expired_at IS NULL AND '.str_replace('s.', 'x.', $whose), 'expired_at = now()'),
        ];
    }
}
