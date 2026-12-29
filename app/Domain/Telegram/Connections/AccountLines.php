<?php

declare(strict_types=1);

namespace App\Domain\Telegram\Connections;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Telegram gives a support account a new connection id at every reconnect. The account stays the
 * same line: message numbers belong to it, and a customer who wrote to it wrote to it today too.
 */
final class AccountLines
{
    /**
     * Every connection id the account behind this one has had on this bot.
     *
     * @return non-empty-list<string>
     */
    public function idsOf(string $botId, string $connectionId): array
    {
        /** @var list<string> $ids */
        $ids = $this->ofSameAccount($botId, $connectionId)->pluck('connection_id')->all();

        return $ids === [] ? [$connectionId] : $ids;
    }

    /**
     * SEC-04: a connection takes in messages when it is active, or paused after an admin confirmed
     * it (EC-03: "inbound still flows"). A read-only grant is saved as paused before anybody has
     * seen the account, so paused alone is not enough (owner ruling 2026-12-29).
     */
    public function takesInMessages(string $botId, string $connectionId): bool
    {
        return $this->open(DB::table('telegram_business_connections')
            ->where('bot_id', $botId)->where('connection_id', $connectionId))->exists();
    }

    /** The connection on which this account takes in messages today: this one, or a later one. */
    public function openIdFor(string $botId, string $connectionId): ?string
    {
        if ($this->takesInMessages($botId, $connectionId)) {
            return $connectionId;
        }
        $id = $this->open($this->ofSameAccount($botId, $connectionId))
            ->orderByRaw("(state = 'active') DESC, created_at DESC")->value('connection_id');

        return is_string($id) ? $id : null;
    }

    private function ofSameAccount(string $botId, string $connectionId): Builder
    {
        return DB::table('telegram_business_connections')
            ->where('bot_id', $botId)
            ->whereIn('account_user_id', DB::table('telegram_business_connections')
                ->where('bot_id', $botId)->where('connection_id', $connectionId)->select('account_user_id'));
    }

    private function open(Builder $query): Builder
    {
        return $query->where(static fn (Builder $q): Builder => $q->where('state', 'active')
            ->orWhere(static fn (Builder $paused): Builder => $paused->where('state', 'paused')->whereNotNull('confirmed_at')));
    }
}
