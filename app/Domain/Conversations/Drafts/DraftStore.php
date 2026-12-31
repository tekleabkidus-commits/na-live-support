<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Drafts;

use App\Models\Conversation;
use App\Models\MessageDraft;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * FR-20/T-07: the SERVER half of drafts — one row per (user, conversation),
 * last-writer-wins with the updated_at guard, cleared on send, restored after
 * re-login (the row simply persists; Doc 02's session lifecycle never touches
 * it). The local-IndexedDB half and its 2 s cadence live in the inbox app
 * (Doc 07); the 10 s server cadence is the CALLER's rhythm — this store is
 * every-call durable.
 *
 * EC-06: a device saving over a NEWER draft (its updated_at guard is stale)
 * LOSES: the row stays, the save reports the conflict, and the loser's UI shows
 * the "draft updated on another device" toast (i18n key messaging.draft.*; the
 * rendering is Doc 07's). Timestamps compare in DB time (C-11).
 *
 * draft.saved is LOCAL ONLY (FR-26): nothing here touches the outbox, and the
 * events test asserts the name is absent from the catalog.
 */
final class DraftStore
{
    /**
     * `$writer` and `$seq`: the page that saves, and its how-manieth save this is. A save that a
     * later one of the same page has overtaken is not stored (`late`): the last words win.
     * `$replyKey`: the reply on its way that this text begins with (cutSent below).
     *
     * @return array{draft: MessageDraft, conflict: bool, late?: bool}
     */
    public function save(User $user, Conversation $conversation, ?string $body, ?CarbonImmutable $expectedUpdatedAt, ?string $writer = null, ?int $seq = null, ?string $replyKey = null): array
    {
        return DB::transaction(function () use ($user, $conversation, $body, $expectedUpdatedAt, $writer, $seq, $replyKey): array {
            $about = ['writer' => $writer, 'writer_seq' => $seq, 'reply_key' => $replyKey];
            $existing = MessageDraft::query()
                ->where('user_id', $user->identifier())
                ->where('conversation_id', $conversation->identifier())
                ->lockForUpdate()
                ->first();

            if (! $existing instanceof MessageDraft) {
                $draft = MessageDraft::query()->createOrFirst([
                    'user_id' => $user->identifier(),
                    'conversation_id' => $conversation->identifier(),
                ], ['id' => (string) Str::uuid7(), 'body' => $body, ...$about]);
                if ($draft->wasRecentlyCreated) {
                    return ['draft' => $draft, 'conflict' => false];
                }
                // Another first save came in between: now there is a row to look at.
                $existing = MessageDraft::query()->lockForUpdate()->findOrFail($draft->identifier());
            }

            if ($writer !== null && $seq !== null && $existing->writer === $writer && $existing->writer_seq > $seq) {
                return ['draft' => $existing, 'conflict' => false, 'late' => true];
            }

            // EC-06: the guard — a writer holding a STALE updated_at is the
            // loser; the newer draft stands and the caller shows the toast.
            $current = $existing->getAttribute('updated_at');

            if ($expectedUpdatedAt !== null && $current instanceof \DateTimeInterface
                && CarbonImmutable::instance($current)->greaterThan($expectedUpdatedAt)) {
                return ['draft' => $existing, 'conflict' => true];
            }

            $existing->fill(['body' => $body, 'cleared_at' => null, ...$about])->save();

            return ['draft' => $existing, 'conflict' => false];
        });
    }

    public function for(User $user, Conversation $conversation): ?MessageDraft
    {
        $draft = MessageDraft::query()
            ->where('user_id', $user->identifier())
            ->where('conversation_id', $conversation->identifier())
            ->whereNull('cleared_at')
            ->first();

        return $draft instanceof MessageDraft ? $draft : null;
    }

    /** FR-20: cleared on send — a tombstone, not a delete (the table REVOKEs DELETE). */
    public function clearOnSend(User $user, Conversation $conversation): void
    {
        MessageDraft::query()
            ->where('user_id', $user->identifier())
            ->where('conversation_id', $conversation->identifier())
            ->update(['body' => null, 'cleared_at' => DB::raw('now()')]);
    }

    /**
     * FR-20 for a page that says what its draft was: the draft is cleared when it IS the
     * text that was sent, when it is the BEGINNING of that text (a half the page saved
     * before the whole was typed — the page cannot always name it: the save of the whole
     * may never have arrived), or when it is the earlier state the page names — and only
     * then. A send can be answered late (a slow connection, the waiting list): by then
     * the draft may hold the next text the agent is writing, and that one is not the
     * server's to throw away. Both sides are compared as the server stores them.
     */
    public function clearSent(User $user, Conversation $conversation, string $sentBody, ?string $earlierState = null): void
    {
        MessageDraft::query()
            ->where('user_id', $user->identifier())
            ->where('conversation_id', $conversation->identifier())
            ->where('body', '<>', '')
            ->where(function ($draft) use ($sentBody, $earlierState): void {
                $draft->whereRaw('starts_with(?::text, body)', [$sentBody]);
                if ($earlierState !== null) {
                    $draft->orWhere('body', $earlierState);
                }
            })
            ->update(['body' => null, 'cleared_at' => DB::raw('now()')]);
    }

    /**
     * FR-20: the agent typed on below a reply that was on its way, and that was saved: the reply
     * and the next line. The reply under `$replyKey` is stored now, so its words leave the draft
     * and the next line stays. Only a draft that names this reply is cut: a new text that merely
     * begins with the same words is the agent's.
     */
    public function cutSent(User $user, Conversation $conversation, string $sentBody, string $replyKey): void
    {
        DB::transaction(function () use ($user, $conversation, $sentBody, $replyKey): void {
            $draft = MessageDraft::query()
                ->where('user_id', $user->identifier())
                ->where('conversation_id', $conversation->identifier())
                ->where('reply_key', $replyKey)
                ->lockForUpdate()
                ->first();
            $rest = $draft instanceof MessageDraft ? self::below((string) $draft->body, $sentBody) : null;

            if ($draft instanceof MessageDraft && $rest !== null) {
                $draft->fill(['body' => $rest, 'reply_key' => null])->save();
            }
        });
    }

    /** What stands on a new line below `$sent` in `$body`; null: nothing does. */
    public static function below(string $body, string $sent): ?string
    {
        if ($sent === '' || ! str_starts_with($body, $sent)) {
            return null;
        }
        $rest = substr($body, strlen($sent));

        // (Blanks as the middleware takes them off the ends of a text: also the no-break space.)
        $next = (string) preg_replace('/^[\s\p{Cf}]+/u', '', $rest);

        return preg_match('/^[\s\p{Cf}]*?\n/u', $rest) === 1 && $next !== '' ? $next : null;
    }
}
