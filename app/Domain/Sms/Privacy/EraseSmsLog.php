<?php

declare(strict_types=1);

namespace App\Domain\Sms\Privacy;

use App\Domain\Privacy\Erasure\ErasureScope;
use App\Domain\Privacy\Erasure\TableErasure;
use App\Domain\Privacy\Erasure\TableStep;

/**
 * The number and the text of every SMS to the customer; one that still waits is not sent. When it
 * was sent and what it cost stays for the bill. The opt-out list is not touched: without it, the
 * next broadcast would reach somebody who said no (decision D-9).
 */
final class EraseSmsLog extends TableErasure
{
    public const ERASED = 'erased';

    public function stage(): string
    {
        return 'sms';
    }

    protected function steps(ErasureScope $scope): array
    {
        $whose = [$scope->conversations('x.conversation_id'), $scope->tickets('x.ticket_id')];
        if ($scope->full()) {
            $whose[] = $scope->customers('x.customer_id');
            $whose[] = '(x.customer_id IS NULL AND x.phone = ANY('.$scope->texts($scope->phones()).'))';
        }

        return [
            new TableStep('sms', 'sms_messages', '('.implode(' OR ', $whose).") AND {$scope->notHeld('x.conversation_id', 'x.ticket_id')} AND x.phone <> 'erased' AND {$scope->until('x.created_at')}", "phone = 'erased', rendered_body = NULL, raw_dlrs = '[]', guard_log = '[]', attempts = '[]', provider_id = NULL,
                skip_reason = CASE WHEN y.state IN ('queued', 'held') THEN 'no_phone' ELSE y.skip_reason END, state = CASE WHEN y.state IN ('queued', 'held') THEN 'skipped' ELSE y.state END"),
        ];
    }
}
