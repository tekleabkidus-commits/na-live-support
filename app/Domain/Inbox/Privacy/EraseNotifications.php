<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Privacy;

use App\Domain\Privacy\Erasure\ErasureScope;
use App\Domain\Privacy\Erasure\TableErasure;
use App\Domain\Privacy\Erasure\TableStep;

/** The bell's notes to staff about these conversations and tickets. */
final class EraseNotifications extends TableErasure
{
    public function stage(): string
    {
        return 'notifications';
    }

    protected function steps(ErasureScope $scope): array
    {
        $about = static fn (string $ticket, string $conversation): string => "({$scope->conversations($conversation)} OR {$scope->tickets($ticket)}) AND {$scope->until('x.created_at')}";

        return [
            new TableStep('notifications', 'inbox_notifications', $about('x.ticket_id', 'x.conversation_id')),
            // The same notice as an email or an SMS to staff. The empty row stays: it is what stops the event from being told a second time.
            new TableStep('notifications', 'notification_deliveries', "x.payload <> '{}' AND ".$about("(x.payload->>'ticket_id')::uuid", "(x.payload->>'conversation_id')::uuid"),
                "payload = '{}', state = CASE y.state WHEN 'waiting' THEN 'skipped' ELSE y.state END"),
        ];
    }
}
