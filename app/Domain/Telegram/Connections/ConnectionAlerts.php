<?php

declare(strict_types=1);

namespace App\Domain\Telegram\Connections;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The support accounts that do not work right now (Doc 05 FR-09, SEC-04) — the one answer behind
 * the red banner and the 10-minute bell.
 *
 * One support account counts once: Telegram gives it a new connection id at every reconnect, so
 * its newest connection that has not ended speaks for it. An account nobody ever accepted, and
 * that is gone, needs nothing; neither do the accounts of an archived bot.
 *
 * Anybody on Telegram can add a public bot to his own account, under a name of his choice. So an
 * account no admin ever accepted is never shown to the staff (SEC-04): the people who manage bots
 * hear of it after ten minutes, and nothing tells them to accept it. An account that WAS accepted
 * and waits again after a reconnect is ours: its customers are not heard, so it is loud at once.
 */
final class ConnectionAlerts
{
    /**
     * What the red banner shows to everyone in the inbox, in the reader's language.
     *
     * @return list<array{id: string, state: string, text: string}>
     */
    public function forBanner(): array
    {
        return $this->shown(array_filter($this->rows(), static fn (object $row): bool => $row->accepted));
    }

    /**
     * The Bots page: the same, and for the people who can decide also the accounts nobody accepted.
     *
     * @return list<array{id: string, state: string, text: string}>
     */
    public function forBotsPage(bool $mayDecide): array
    {
        return $this->shown(array_filter($this->rows(), static fn (object $row): bool => $row->accepted || ($mayDecide && $row->overdue)));
    }

    /** Whether an admin ever accepted the account behind this connection. */
    public function everAccepted(string $connectionId): bool
    {
        return DB::table('telegram_business_connections as c')
            ->join('telegram_business_connections as k', 'k.account_user_id', '=', 'c.account_user_id')
            ->where('c.connection_id', $connectionId)
            ->where(static fn (Builder $q): Builder => $q->whereNotNull('k.confirmed_at')->orWhere('k.state', 'active'))
            ->exists();
    }

    /**
     * @param  array<int, object{id: string, account_name: string, bot_username: string, state: string}>  $rows
     * @return list<array{id: string, state: string, text: string}>
     */
    private function shown(array $rows): array
    {
        $alerts = [];
        foreach ($rows as $row) {
            $alerts[] = ['id' => $row->id, 'state' => $row->state, 'text' => (string) __('telegram.alerts.'.$row->state, [
                'account' => $row->account_name,
                'bot' => $row->bot_username,
            ])];
        }

        return $alerts;
    }

    /**
     * SEC-04's "alert after 10 min": accounts nobody has confirmed, so their customers are not heard.
     *
     * @return list<object{id: string, connection_id: string, since: string}>
     */
    public function overdueUnconfirmed(): array
    {
        return array_values(array_filter(
            $this->rows(),
            static fn (object $row): bool => ($row->overdue && $row->state === 'unaccepted') || in_array($row->state, ['reconnected', 'paused_unconfirmed'], true),
        ));
    }

    /** @return list<object{id: string, connection_id: string, account_name: string, bot_username: string, state: string, since: string, overdue: bool, accepted: bool}> */
    private function rows(): array
    {
        $minutes = config('telegram.pending_alert_minutes');

        /** @var list<object{id: string, connection_id: string, account_name: string, bot_username: string, state: string, since: string, overdue: bool, accepted: bool}> $rows */
        $rows = DB::select(
            <<<'SQL'
                SELECT id, connection_id, account_name, bot_username, since, overdue, accepted,
                       CASE WHEN confirmed OR state IN ('active', 'revoked') THEN state
                            WHEN NOT accepted THEN 'unaccepted'
                            WHEN state = 'paused' THEN 'paused_unconfirmed'
                            ELSE 'reconnected' END AS state
                  FROM (
                    SELECT DISTINCT ON (c.account_user_id)
                           c.id, c.connection_id, c.account_name, b.username AS bot_username, c.state,
                           c.state <> 'pending' AND c.confirmed_at IS NOT NULL AS confirmed,
                           EXISTS (SELECT 1 FROM telegram_business_connections k
                                    WHERE k.account_user_id = c.account_user_id
                                      AND (k.confirmed_at IS NOT NULL OR k.state = 'active')) AS accepted,
                           c.last_state_changed_at AS since,
                           c.last_state_changed_at <= clock_timestamp() - make_interval(mins => ?) AS overdue
                      FROM telegram_business_connections c
                      JOIN telegram_bots b ON b.id = c.bot_id AND b.status = 'active'
                     WHERE NOT (c.state = 'revoked' AND c.confirmed_at IS NULL)
                     ORDER BY c.account_user_id, (c.state = 'revoked'), c.created_at DESC, c.id DESC
                ) newest
                 WHERE state <> 'active'
                 ORDER BY account_name, id
                SQL,
            [is_int($minutes) ? $minutes : 10],
        );

        return $rows;
    }
}
