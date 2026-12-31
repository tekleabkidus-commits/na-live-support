<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Privacy;

use App\Domain\Privacy\Erasure\ErasureScope;
use App\Domain\Privacy\Erasure\TableErasure;
use App\Domain\Privacy\Erasure\TableStep;

/** Messages of both sides, internal notes, earlier versions, drafts, and messages that never got in. */
final class EraseMessages extends TableErasure
{
    public function stage(): string
    {
        return 'messages';
    }

    protected function steps(ErasureScope $scope): array
    {
        $here = $scope->conversations('x.conversation_id');
        $steps = [
            new TableStep('message_versions', 'message_revisions', "{$here} AND {$scope->until('x.message_created_at')}"),
            // Copies made for a hold that is over. Conversations that are still held are not in this scope.
            new TableStep('messages', 'legal_hold_messages', "{$here} AND {$scope->until('x.message_created_at')}"),
            new TableStep('drafts', 'message_drafts', $here),
            new TableStep('form_answers', 'form_flow_checkpoints', $here),
            new TableStep('messages', 'messages', "{$here} AND {$scope->until('x.created_at')}"),
        ];
        // A message that could not be read stands in its raw form; it is found by the chat's address.
        foreach (array_unique(array_column($scope->chats(), 'chat')) as $chat) {
            if (strlen($chat) >= 5) {
                $steps[] = new TableStep('messages', 'message_dead_letters', 'x.payload::text ~ '.$scope->text('(?<![0-9A-Za-z-])'.preg_quote($chat).'(?![0-9A-Za-z-])'));
            }
        }

        return $steps;
    }
}
