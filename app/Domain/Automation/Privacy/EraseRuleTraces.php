<?php

declare(strict_types=1);

namespace App\Domain\Automation\Privacy;

use App\Domain\Privacy\Erasure\ErasureScope;
use App\Domain\Privacy\Erasure\TableErasure;
use App\Domain\Privacy\Erasure\TableStep;

/** What a rule compared, word for word. Which rule ran, and that it did, stays. */
final class EraseRuleTraces extends TableErasure
{
    public function stage(): string
    {
        return 'automation';
    }

    protected function steps(ErasureScope $scope): array
    {
        return [
            new TableStep('rule_traces', 'automation_rule_executions', "x.condition_results <> '[]' AND {$scope->tickets("(x.context_ref->>'ticket_id')::uuid")}", "condition_results = '[]'"),
        ];
    }
}
