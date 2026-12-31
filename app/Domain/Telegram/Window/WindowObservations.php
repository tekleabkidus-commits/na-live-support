<?php

declare(strict_types=1);

namespace App\Domain\Telegram\Window;

use App\Support\Settings\SettingsRepository;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What Telegram has shown about the reply window of each support account (Doc 05 FR-21, BR-05, EC-14; frame D02).
 *
 * A refused reply proves that the window was at most as long as the time since the customer last wrote. The
 * shortest such time is the limit of that account from then on: WindowTracker takes the smaller of it and the
 * setting, so what Telegram does wins over what is configured, whatever number stands on the screen.
 */
final class WindowObservations
{
    /**
     * Under an hour is recorded and never becomes a limit: the setting itself cannot be shorter, and one odd
     * answer must not shut every chat of an account.
     */
    private const SHORTEST_LIMIT_SECONDS = 3600;

    /** The learned limit in seconds of the account behind a conversation `c`, or NULL. Used inside WindowTracker's one UPDATE. */
    public const LIMIT_SQL = <<<'SQL'
        (SELECT min(o.observed_seconds)
           FROM telegram_window_observations o
           JOIN telegram_business_connections k ON k.bot_id = o.bot_id AND k.account_user_id = o.account_user_id
          WHERE k.connection_id = c.business_connection_id AND k.bot_id::text = c.channel_ref_id
            AND o.observed_seconds >= 3600)
        SQL;

    private const SHOWN = 10;

    public function __construct(
        private readonly SettingsRepository $settings,
        private readonly TenantContext $context,
    ) {}

    /**
     * Keep what a refusal showed. False when it showed nothing new: it came at or after the end that we expected,
     * nobody knows the account, or this same refusal is written already (C-09).
     */
    public function record(string $messageId): bool
    {
        // Every time here is the database's (C-11): when the customer wrote and when the reply ended as failed.
        $seen = DB::selectOne(sprintf(<<<'SQL'
            SELECT k.bot_id, k.account_user_id, %s AS learned,
                   floor(extract(epoch FROM ((m.delivery_error->>'failed_final_at')::timestamptz - (
                       SELECT max(i.created_at) FROM messages i
                        WHERE i.conversation_id = c.id AND i.author_type = 'customer'
                          AND i.created_at <= (m.delivery_error->>'failed_final_at')::timestamptz))))::int AS seconds
              FROM messages m
              JOIN conversations c ON c.id = m.conversation_id
              JOIN telegram_business_connections k ON k.connection_id = c.business_connection_id AND k.bot_id::text = c.channel_ref_id
             WHERE m.id = ?
            SQL, self::LIMIT_SQL), [$messageId]);

        if (! is_object($seen) || ! is_numeric($seen->seconds ?? null)) {
            return false;
        }
        $hours = $this->settings->get('telegram.business.window_hours');
        $hours = is_int($hours) ? $hours : 24;
        $expected = min($hours * 3600, is_numeric($seen->learned ?? null) ? (int) $seen->learned : PHP_INT_MAX);
        $seconds = max(0, (int) $seen->seconds);
        if ($seconds >= $expected) {
            return false;
        }

        return DB::table('telegram_window_observations')->insertOrIgnore([
            'id' => (string) Str::uuid7(), 'tenant_id' => $this->context->tenantId(),
            'bot_id' => $seen->bot_id ?? null, 'account_user_id' => $seen->account_user_id ?? null,
            'message_id' => $messageId, 'configured_hours' => $hours, 'observed_seconds' => $seconds,
        ]) === 1;
    }

    /**
     * The calibration record, newest first.
     *
     * @return list<array{account: string, at: string, configured_hours: int, observed_seconds: int, limits: bool}>
     */
    public function latest(): array
    {
        return array_values(DB::table('telegram_window_observations as o')
            ->orderByDesc('o.created_at')->orderByDesc('o.id')->limit(self::SHOWN)
            ->get(['o.created_at', 'o.configured_hours', 'o.observed_seconds', DB::raw(<<<'SQL'
                (SELECT coalesce('@' || nullif(k.account_username, ''), k.account_name) FROM telegram_business_connections k
                  WHERE k.bot_id = o.bot_id AND k.account_user_id = o.account_user_id ORDER BY k.created_at DESC LIMIT 1) AS account
                SQL)])
            ->map(static fn (object $o): array => [
                'account' => is_string($o->account) ? $o->account : '',
                'at' => is_scalar($o->created_at) ? (string) $o->created_at : '',
                'configured_hours' => is_numeric($o->configured_hours) ? (int) $o->configured_hours : 0,
                'observed_seconds' => is_numeric($o->observed_seconds) ? (int) $o->observed_seconds : 0,
                'limits' => is_numeric($o->observed_seconds) && (int) $o->observed_seconds >= self::SHORTEST_LIMIT_SECONDS,
            ])->all());
    }

    /**
     * BR-05: the most hours that any connected account can still use, or null when one of them has no limit yet.
     * A larger number in the setting would promise agents a time that no account has.
     */
    public function mostHours(): ?int
    {
        $row = DB::selectOne(<<<'SQL'
            SELECT count(*) FILTER (WHERE line.seconds IS NULL) AS free, max(line.seconds) AS seconds
              FROM (SELECT (SELECT min(o.observed_seconds) FROM telegram_window_observations o
                             WHERE o.bot_id = k.bot_id AND o.account_user_id = k.account_user_id AND o.observed_seconds >= 3600) AS seconds
                      FROM telegram_business_connections k
                     WHERE k.state IN ('active', 'paused')
                     GROUP BY k.bot_id, k.account_user_id) AS line
            SQL);

        return is_object($row) && is_numeric($row->free ?? null) && (int) $row->free === 0 && is_numeric($row->seconds ?? null)
            ? max(1, intdiv((int) $row->seconds, 3600))
            : null;
    }
}
