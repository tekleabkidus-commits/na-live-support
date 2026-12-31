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
        return [new TableStep('notifications', 'inbox_notifications', "({$scope->conversations('x.conversation_id')} OR {$scope->tickets('x.ticket_id')}) AND {$scope->until('x.created_at')}")];
    }
}
