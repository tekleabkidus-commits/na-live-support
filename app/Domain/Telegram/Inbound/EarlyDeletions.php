<?php

declare(strict_types=1);

namespace App\Domain\Telegram\Inbound;

use App\Domain\Telegram\Connections\AccountLines;
use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A customer deleted a message that is not saved here yet (Doc 16 EC-06, Doc 05 FR-12): it waits
 * behind a switch that is off, or it stands further back in the queue, because a message takes two
 * jobs and its deletion one. The deletion is written down and applied the moment the message is
 * there, whoever of the two comes first.
 *
 * Nothing can slip between: the deletion is noted before the message is looked for a second time,
 * and the message is saved before the note is looked for. So at least one of the two sees the
 * other, and only the one that removes the note makes the deletion.
 */
final class EarlyDeletions
{
    private const KEEP_DAYS = 30;

    public function __construct(private readonly TenantContext $context, private readonly AccountLines $lines) {}

    public function note(string $botId, string $chatId, string $messageId, string $connectionId): void
    {
        DB::table('early_message_deletions')->insertOrIgnore([
            'id' => (string) Str::uuid7(), 'tenant_id' => $this->context->tenantId(), 'channel' => 'telegram', 'channel_ref_id' => $botId,
            'external_chat_id' => $chatId, 'external_message_id' => $messageId, 'connection_id' => $connectionId,
        ]);
    }

    /**
     * @param  string  $savedOn  the connection the message was saved on
     * @param  Closure(): mixed  $delete
     */
    public function apply(string $botId, string $chatId, string $messageId, string $savedOn, Closure $delete): bool
    {
        /** @var array<string, string> $notes */
        $notes = DB::table('early_message_deletions')->where('channel', 'telegram')->where('channel_ref_id', $botId)
            ->where('external_chat_id', $chatId)->where('external_message_id', $messageId)->pluck('connection_id', 'id')->all();
        foreach ($notes as $id => $connectionId) {
            // Telegram numbers messages per account: the same number on another account is another message.
            if (! in_array($savedOn, $this->lines->idsOf($botId, $connectionId), true)) {
                continue;
            }
            $made = DB::transaction(static function () use ($id, $delete): bool {
                if (DB::table('early_message_deletions')->where('id', $id)->delete() !== 1) {
                    return false;
                }
                $delete();

                return true;
            });
            if ($made) {
                return true;
            }
        }

        return false;
    }

    /** Deletions of messages that never came. While something still waits from before that day, its deletion is kept too. */
    public function forgetOld(): int
    {
        return DB::table('early_message_deletions')
            ->whereRaw('noted_at < LEAST(clock_timestamp() - make_interval(days => ?), (SELECT min(parked_at) FROM parked_module_work WHERE released_at IS NULL))', [self::KEEP_DAYS])
            ->delete();
    }
}
