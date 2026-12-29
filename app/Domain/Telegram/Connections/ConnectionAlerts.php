<?php

declare(strict_types=1);

namespace App\Domain\Telegram\Connections;

use Illuminate\Support\Facades\DB;

/**
 * The support accounts that do not work right now (Doc 05 FR-09, SEC-04) — the one answer behind
 * the red banner and the 10-minute bell.
 *
 * One support account counts once: Telegram gives it a new connection id at every reconnect, so
 * its newest connection that has not ended speaks for it. An account nobody ever accepted, and
 * that is gone, needs nothing; neither do the accounts of an archived bot.
 */
final class ConnectionAlerts
{
    /**
     * What the banner shows, in the reader's language.
     *
     * @return list<array{id: string, state: string, text: string}>
     */
    public function forBanner(): array
    {
        $alerts = [];
        foreach ($this->rows() as $row) {
            // Waiting for a few minutes is a normal part of connecting an account.
            if ($row->state === 'pending' && ! $row->overdue) {
                continue;
            }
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
            static fn (object $row): bool => $row->overdue && in_array($row->state, ['pending', 'paused_unconfirmed'], true),
        ));
    }

    /** @return list<object{id: string, connection_id: string, account_name: string, bot_username: string, state: string, since: string, overdue: bool}> */
    private function rows(): array
    {
        $minutes = config('telegram.pending_alert_minutes');

        /** @var list<object{id: string, connection_id: string, account_name: string, bot_username: string, state: string, since: string, overdue: bool}> $rows */
        $rows = DB::select(
            <<<'SQL'
                SELECT * FROM (
                    SELECT DISTINCT ON (c.account_user_id)
                           c.id, c.connection_id, c.account_name, b.username AS bot_username,
                           CASE WHEN c.state = 'paused' AND c.confirmed_at IS NULL THEN 'paused_unconfirmed' ELSE c.state END AS state,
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
