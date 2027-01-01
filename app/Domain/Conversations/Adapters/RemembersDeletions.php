<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Adapters;

use App\Models\Message;
use Closure;

/**
 * Capability extension: a channel that tells the platform when a customer deletes a message, in an
 * update of its own (Doc 04 FR-21). That update can be read before the message is saved, so the
 * inbound pipeline asks once more as soon as it is.
 */
interface RemembersDeletions
{
    /**
     * Was this message deleted before it was here? Then $delete runs, once, together with
     * forgetting the note.
     *
     * @param  Closure(): mixed  $delete
     */
    public function applyEarlyDeletion(string $channelRefId, string $externalChatId, Message $message, Closure $delete): bool;
}
