<?php

declare(strict_types=1);

namespace App\Domain\Ai\KillSwitch;

use App\Domain\Conversations\Storage\MessageRepository;
use App\Models\Conversation;
use App\Models\Message;

/**
 * FR-18 / AC-08 for an answer that is WRITTEN and not sent yet: it waits in the sending line, and
 * the chatbot is switched off. The lane worker asks here right before every send.
 *
 * GENERATED is the whole list of what a switch can stop, by the key the text was composed under.
 * Everything else the assistant sends is a fixed text, and no switch stops it: the hand-over
 * (`handoff:`), gambling help (`rg-override:`, N-10), a blocked topic (`deflect:`), a language it
 * does not speak (`unsupported:`). A key nobody listed here goes out.
 */
final class WaitingAnswers
{
    public const GENERATED = ['answer:', 'resolve:'];

    /** The reason code of an answer that was not sent because the chatbot was switched off. */
    public const STOPPED = 'ai_switched_off';

    public function __construct(
        private readonly KillSwitches $switches,
        private readonly MessageRepository $messages,
    ) {}

    public function stops(Message $message, Conversation $conversation): bool
    {
        return $this->decisionOf($message) !== null && $this->switches->stops(SwitchScope::conversation('chatbot', $conversation));
    }

    /** The classify decision a generated answer belongs to; null for every other message. */
    public function decisionOf(Message $message): ?string
    {
        if ($message->author_type !== 'ai' || $message->direction !== 'out') {
            return null;
        }

        // Of a split text only part 1 carries the key itself (ComposeOutbound).
        $first = ($message->splitPosition()['index'] ?? 1) === 1 ? $message : ($this->messages->splitParts($message)[0] ?? $message);
        foreach (self::GENERATED as $prefix) {
            if (str_starts_with((string) $first->client_idempotency_key, $prefix)) {
                return substr((string) $first->client_idempotency_key, strlen($prefix));
            }
        }

        return null;
    }
}
