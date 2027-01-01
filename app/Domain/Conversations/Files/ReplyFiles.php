<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Files;

use App\Domain\Conversations\Media\MediaStore;
use App\Models\Conversation;
use App\Models\MessageUpload;
use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The files that wait in a person's reply box (ADR 0083). They are on the server from the moment they are
 * chosen, so a reload, another device or a lost connection loses none of them (Doc 04 FR-20).
 *
 * Every row here was scanned and is clean: {@see ReplyFileIntake} is the only writer, and it writes after
 * the scan. A file is always asked for together with its person and its chat; anything else is "not there".
 */
final class ReplyFiles
{
    /** More than this many do not go into one reply. (The documents name no number; ten is what Telegram groups at most.) */
    public const MOST = 10;

    /** A file that nobody sent goes after this time. */
    public const KEPT_DAYS = 7;

    public function __construct(
        private readonly MediaStore $store,
        private readonly AuditLogger $audit,
    ) {}

    /** @return list<MessageUpload> oldest first */
    public function waiting(Conversation $conversation, User $user): array
    {
        return array_values($this->of($conversation, $user->identifier())
            ->whereNull('used_at')->whereNull('removed_at')
            ->orderBy('created_at')->orderBy('id')
            ->get()->all());
    }

    public function underKey(Conversation $conversation, User $user, string $clientKey): ?MessageUpload
    {
        return $this->of($conversation, $user->identifier())->where('client_key', $clientKey)->first();
    }

    /** One file that is still there, also one that a message carries already. */
    public function find(Conversation $conversation, User $user, string $id): ?MessageUpload
    {
        return $this->of($conversation, $user->identifier())->whereKey($id)->whereNull('removed_at')->first();
    }

    /** @param  list<string>  $ids */
    public function allThere(Conversation $conversation, User $user, array $ids): bool
    {
        return $ids === [] || $this->of($conversation, $user->identifier())->whereKey($ids)->whereNull('removed_at')->count() === count($ids);
    }

    /**
     * The files of one reply, in the order the agent has them, marked as used. Inside the transaction that
     * writes the message: a file is never removed under a reply, and never used by a reply that was not written.
     *
     * A file that an earlier reply carries may go out again: the agent changed the text of a reply whose answer
     * was lost, and that is a new message (Doc 07 FR-29).
     *
     * @param  list<string>  $ids
     * @return list<MessageUpload>
     *
     * @throws FileGone
     */
    public function take(Conversation $conversation, ?string $userId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        if ($userId === null || count($ids) > self::MOST || count(array_unique($ids)) !== count($ids)) {
            throw new FileGone;
        }

        $found = $this->of($conversation, $userId)->whereKey($ids)->whereNull('removed_at')
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        if ($found->count() !== count($ids)) {
            throw new FileGone;
        }

        MessageUpload::query()->whereKey($ids)->whereNull('used_at')->update(['used_at' => DB::raw('clock_timestamp()')]);

        return array_map(static fn (string $id): MessageUpload => $found[$id] ?? throw new FileGone, $ids);
    }

    /** The agent takes a file out of the reply box. @return bool false: it was not there, or a message has it */
    public function remove(MessageUpload $file, User $user): bool
    {
        return $this->drop($file, function () use ($file, $user): void {
            $this->audit->record(
                actionKey: 'conversation.file_removed',
                entity: 'message_upload',
                entityId: $file->identifier(),
                actorType: AuditActor::Staff,
                actorId: $user->identifier(),
                payload: ['conversation_id' => $file->conversation_id, 'upload_id' => $file->identifier()],
            );
        });
    }

    /** Which companies have a file that is older and was not sent (the walk's candidate list). */
    public static function tenantsWithFilesOlderThan(int $days): string
    {
        return 'SELECT DISTINCT tenant_id FROM message_uploads WHERE used_at IS NULL AND removed_at IS NULL AND created_at < now() - make_interval(days => '.$days.')';
    }

    /** Files of the bound company that nobody sent in time. @return int how many went */
    public function sweep(int $limit, int $days = self::KEPT_DAYS): int
    {
        $old = MessageUpload::query()
            ->whereNull('used_at')->whereNull('removed_at')
            ->whereRaw('created_at < now() - make_interval(days => ?)', [$days])
            ->orderBy('created_at')->limit(max(1, $limit))->get();
        $gone = 0;

        foreach ($old as $file) {
            $gone += $this->drop($file, static fn () => null) ? 1 : 0;
        }

        return $gone;
    }

    /** The row first: when the store fails, an object without a row stays behind, never a row that promises a file. */
    private function drop(MessageUpload $file, \Closure $alongside): bool
    {
        $dropped = DB::transaction(function () use ($file, $alongside): bool {
            $changed = MessageUpload::query()->whereKey($file->identifier())
                ->whereNull('used_at')->whereNull('removed_at')
                ->update(['removed_at' => DB::raw('clock_timestamp()'), 'file_name' => '']);
            if ($changed === 1) {
                $alongside();
            }

            return $changed === 1;
        });

        if ($dropped) {
            try {
                $this->store->delete($file->storage_key);
            } catch (Throwable $e) {
                Log::warning('a removed file is still in the media store', ['metric' => 'media.upload_left_behind', 'upload_id' => $file->identifier(), 'exception' => $e::class]);
            }
        }

        return $dropped;
    }

    /** @return Builder<MessageUpload> */
    private function of(Conversation $conversation, string $userId): Builder
    {
        return MessageUpload::query()->where('conversation_id', $conversation->identifier())->where('user_id', $userId);
    }
}
