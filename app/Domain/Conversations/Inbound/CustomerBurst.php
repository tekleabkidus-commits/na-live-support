<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Inbound;

use Illuminate\Support\Facades\DB;

/**
 * Doc 04 EC-01's burst, read from the messages themselves: customer messages that follow each
 * other within the 2 s debounce are ONE burst, and its last message — the batch tail — speaks
 * for all of them (Doc 09 FR-06/EC-01).
 *
 * Tail and texts come from the same rule, so every customer message is in exactly one burst and
 * every burst has exactly one tail. A message steps aside only for a stored, newer customer
 * message, whose own `message.received` is already in the outbox. The answer depends only on
 * stored rows, so it is the same however early, late or often it is asked — but it is FINAL only
 * once secondsUntilFinal() is 0; the caller waits for that.
 *
 * Time is the database's (C-11) and the order is FR-07's (created_at, id). Quarantined messages
 * (FR-11), what the account owner types on the phone (Doc 05 FR-11/BR-03) and what the channel's
 * self-service took (a press on a menu button after a question) take no part.
 *
 * One gap is left: a newer message whose transaction commits just after the question, though it
 * was stamped just before the 2 s ended. Then both are classified. Nothing is lost.
 */
final class CustomerBurst
{
    /** EC-01: "a 2 s debounce". */
    public const DEBOUNCE_SECONDS = 2;

    /** Whole seconds until no newer message can join this one any more; 0 = the burst is final. */
    public function secondsUntilFinal(string $messageId): int
    {
        /** @var object{seconds: int}|null $row */
        $row = DB::selectOne(
            'SELECT GREATEST(0, CEIL(EXTRACT(EPOCH FROM created_at - clock_timestamp()) + ?))::int AS seconds FROM messages WHERE id = ?',
            [self::DEBOUNCE_SECONDS, $messageId],
        );

        return $row === null ? 0 : $row->seconds;
    }

    /** Did the customer write again within the debounce? Then that message carries this one. */
    public function isSuperseded(string $messageId): bool
    {
        return DB::selectOne(
            "SELECT 1 FROM messages asked JOIN messages newer ON newer.conversation_id = asked.conversation_id
             WHERE asked.id = ? AND newer.direction = 'in' AND newer.author_type = 'customer' AND NOT newer.quarantined
               AND newer.channel_meta->'self_service' IS NULL
               AND (newer.created_at, newer.id) > (asked.created_at, asked.id)
               AND newer.created_at <= asked.created_at + make_interval(secs => ?)
             LIMIT 1",
            [$messageId, self::DEBOUNCE_SECONDS],
        ) !== null;
    }

    /** The texts of the burst that ends with this message, oldest first. */
    public function text(string $messageId): string
    {
        return implode("\n", array_filter(array_column($this->messages($messageId), 'body'), static fn (?string $body): bool => trim((string) $body) !== ''));
    }

    /**
     * The messages of the burst that ends with this one, oldest first: from here back, message
     * by message, for as long as the next older one is within the debounce.
     *
     * @return list<object{id: string, body: ?string, media: ?string, deleted_at: ?string}>
     */
    public function messages(string $messageId): array
    {
        /** @var list<object{id: string, body: ?string, media: ?string, deleted_at: ?string}> $rows */
        $rows = DB::select(
            "WITH RECURSIVE burst AS (
                 SELECT id, conversation_id, created_at, body, media, deleted_at FROM messages WHERE id = ?
                 UNION ALL
                 SELECT older.* FROM burst CROSS JOIN LATERAL (
                     SELECT id, conversation_id, created_at, body, media, deleted_at FROM messages
                     WHERE conversation_id = burst.conversation_id
                       AND direction = 'in' AND author_type = 'customer' AND NOT quarantined
                       AND channel_meta->'self_service' IS NULL
                       AND (created_at, id) < (burst.created_at, burst.id)
                       AND created_at >= burst.created_at - make_interval(secs => ?)
                     ORDER BY created_at DESC, id DESC LIMIT 1
                 ) older
             )
             SELECT id, body, media, deleted_at FROM burst ORDER BY created_at, id",
            [$messageId, self::DEBOUNCE_SECONDS],
        );

        return $rows;
    }
}
