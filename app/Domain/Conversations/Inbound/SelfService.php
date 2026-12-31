<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Inbound;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * A customer's message that the channel's own self-service answers: a command, a press on a menu
 * button, the score of a survey, the answer to a form question (Doc 05 FR-25/FR-27, Doc 12
 * FR-21/FR-25; ADR 0082). It stays in the thread like every message. It is no question for the
 * support team: it opens and reopens no ticket, starts no reply clock and gets no AI turn.
 *
 * The channel's CustomerMessageHooks decides that in the transaction that saves the message, so
 * the consumers of `message.received` can never see it undecided. The mark is
 * `channel_meta.self_service`:
 *   act        what the customer did (the channel's own word)
 *   words      true: the customer's own words. They are still read for gambling harm (Doc 09
 *              FR-13: "regardless of all other state (even mid-form)")
 *   for_staff  true: the customer waits for a person now (reply clocks and rules see it)
 *   done       set in the transaction of the answer
 *
 * No channel name is read here (N-20): the answer is a turn that the channel registers.
 */
final class SelfService
{
    /** @var array<string, Closure(string): void> channel → the turn that answers one message */
    private array $turns = [];

    /** @param Closure(string): void $turn gets the id of a taken message; safe to run twice */
    public function register(string $channel, Closure $turn): void
    {
        $this->turns[$channel] = $turn;
    }

    /** Runs the turn again for a message whose own job was lost (TicketlessSweep). */
    public function answer(string $messageId): void
    {
        $channel = DB::table('messages')->join('conversations', 'conversations.id', '=', 'messages.conversation_id')
            ->where('messages.id', $messageId)->value('conversations.channel');

        if (is_string($channel) && isset($this->turns[$channel])) {
            ($this->turns[$channel])($messageId);
        }
    }

    /** @param array<string, mixed> $mark */
    public static function take(string $messageId, array $mark): void
    {
        DB::update(
            "UPDATE messages SET channel_meta = channel_meta || jsonb_build_object('self_service', ?::jsonb) WHERE id = ?",
            [json_encode($mark, JSON_THROW_ON_ERROR), $messageId],
        );
    }

    public static function done(string $messageId): void
    {
        DB::update("UPDATE messages SET channel_meta = jsonb_set(channel_meta, '{self_service,done}', 'true') WHERE id = ? AND channel_meta->'self_service' IS NOT NULL", [$messageId]);
    }

    /** @return array<string, mixed>|null null: an ordinary message */
    public static function markOf(mixed $messageId): ?array
    {
        if (! is_string($messageId)) {
            return null;
        }
        $mark = DB::table('messages')->where('id', $messageId)->selectRaw("channel_meta->'self_service' AS mark")->value('mark');
        $decoded = is_string($mark) ? json_decode($mark, true) : null;

        if (! is_array($decoded)) {
            return null;
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
