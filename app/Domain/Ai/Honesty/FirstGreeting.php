<?php

declare(strict_types=1);

namespace App\Domain\Ai\Honesty;

use App\Domain\Ai\KillSwitch\WaitingAnswers;
use App\Domain\Ai\Rg\RgLanding;
use App\Domain\Conversations\Outbound\DeliveryState;
use App\Models\Conversation;
use App\Models\Message;

/**
 * FR-19a's "first greeting": the assistant's FIRST outbound message in a
 * conversation is prefixed with the (gated) greeting for the customer's
 * language. Every AI compose in the turn and the handoff template go
 * through here — EXCEPT the RG template (BR-03: byte-verified operator
 * text; the template carries its own wording and is never altered).
 */
final class FirstGreeting
{
    public function __construct(
        private readonly Disclosure $disclosure,
        private readonly WaitingAnswers $answers,
    ) {}

    /**
     * @param  bool  $fixed  a text that no switch stops (WaitingAnswers): it can overtake a generated
     *                       answer that still waits, so it does not count on that one's greeting
     */
    public function prefixIfFirst(string $conversationId, string $language, string $text, bool $fixed = false): string
    {
        return $this->hasSpoken($conversationId, $fixed) ? $text : $this->disclosure->greeting($language)."\n\n".$text;
    }

    /**
     * Did the customer hear the assistant, or will they, before this text? A text that was canceled
     * or failed for good told them nothing, and an answer that waits while the chatbot is switched
     * off will not go out. If in doubt the disclosure is said once more (N-08). Of a split text part 1
     * counts: it carries the greeting. The gambling-help text never carries one (N-10), so it does not count.
     */
    private function hasSpoken(string $conversationId, bool $fixed): bool
    {
        $arrived = [DeliveryState::Sent->value, DeliveryState::Delivered->value];
        $texts = Message::query()->where('conversation_id', $conversationId)->where('direction', 'out')->where('author_type', 'ai')
            ->whereNotIn('delivery_state', [DeliveryState::Canceled->value, DeliveryState::FailedFinal->value])
            ->whereRaw("coalesce(channel_meta->'split'->>'index', '1') = '1'")
            ->whereRaw("coalesce(client_idempotency_key, '') NOT LIKE ?", [RgLanding::TEMPLATE_KEY.'%']);
        if ((clone $texts)->whereIn('delivery_state', $arrived)->exists()) {
            return true;
        }

        $waiting = $texts->get();
        if ($waiting->isEmpty()) {
            return false;
        }
        $conversation = Conversation::query()->findOrFail($conversationId);

        return $waiting->contains(fn (Message $text): bool => $this->answers->decisionOf($text) === null
            || (! $fixed && ! $this->answers->stops($text, $conversation)));
    }
}
