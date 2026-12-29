<?php

declare(strict_types=1);

namespace App\Support\Operations;

use App\Domain\Telegram\Api\TelegramApi;
use App\Domain\Telegram\Api\TelegramApiError;
use App\Support\Tenancy\PlatformActor;
use App\Support\Tenancy\PlatformConnection;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** What Telegram itself says about each connected bot (Doc 05 FR-01, ADR 0026). */
final class TelegramChecks
{
    public function __construct(private readonly TelegramApi $api, private readonly Encrypter $encrypter) {}

    /** @return iterable<Check> */
    public function all(): iterable
    {
        yield new Check('Telegram', $this->address(...), 'Could not read the bots. Check the database lines above.');

        yield from $this->accounts();

        foreach ($this->bots() as $username => $token) {
            yield new Check("Telegram bot @{$username}", fn (): string => $this->webhook($token), 'Telegram cannot be reached from the server.');
        }
    }

    private function address(): string
    {
        $base = config('telegram.webhook_base');
        if (! is_string($base) || ! str_starts_with($base, 'https://')) {
            throw Finding::problem('Telegram does not know where to send messages. Set TELEGRAM_WEBHOOK_BASE to the https:// address of this platform.');
        }
        $count = count($this->bots());

        return $count === 0 ? throw Finding::warning('No bot is connected yet. Connect one in the admin screens.') : "{$count} bot(s) connected";
    }

    /** @return array<string, string> username => encrypted token */
    private function bots(): array
    {
        $bots = [];
        $rows = PlatformConnection::run(
            PlatformActor::PlatformConsole,
            'ADR 0026: ops:doctor asks Telegram about each bot',
            static fn (): array => DB::connection(PlatformConnection::NAME)->table('telegram_bots')
                ->where('status', 'active')->orderBy('username')->pluck('bot_token', 'username')->all(),
        );
        foreach ($rows as $username => $token) {
            $bots[(string) $username] = is_string($token) ? $token : '';
        }

        return $bots;
    }

    /**
     * One line for each phone account of a bot in use: an account that was taken off on purpose
     * stays `revoked` for ever, and must not hide the next one that breaks. The line shows the
     * end of the account's number, because its name is text a stranger can choose.
     *
     * A revoked connection is normal when the same account has an active one: Telegram gives a
     * new connection for each reconnect. One that was never confirmed was never ours
     * (SEC-04): anybody can connect a public bot to a phone of their own.
     *
     * @return iterable<Check>
     */
    private function accounts(): iterable
    {
        $rows = PlatformConnection::run(
            PlatformActor::PlatformConsole,
            'ADR 0026: ops:doctor reads the state of the Telegram connections',
            static fn (): array => DB::connection(PlatformConnection::NAME)->select(<<<'SQL'
                SELECT b.username, right(c.account_user_id::text, 4) AS account,
                       bool_or(c.state = 'paused') AS paused,
                       bool_or(c.state = 'pending' AND greatest(c.last_state_changed_at, t.state_changed_at) < now() - interval '10 minutes') AS pending,
                       bool_or(c.state = 'revoked') AND NOT EXISTS (
                            SELECT 1
                              FROM telegram_business_connections a
                              JOIN telegram_bots ab ON ab.id = a.bot_id AND ab.status = 'active'
                              JOIN tenants ta ON ta.id = a.tenant_id AND ta.state <> 'archived'
                             WHERE a.account_user_id = c.account_user_id AND a.state = 'active') AS revoked
                  FROM tenants t
                  JOIN telegram_bots b ON b.tenant_id = t.id AND b.status = 'active'
                  JOIN telegram_business_connections c ON c.tenant_id = t.id AND c.bot_id = b.id
                 WHERE t.state = 'active' AND (c.state NOT IN ('revoked', 'paused') OR c.confirmed_at IS NOT NULL)
                 GROUP BY b.id, b.username, c.account_user_id
                 ORDER BY b.username, c.account_user_id
                SQL),
        );

        foreach ($rows as $row) {
            $row = (array) $row;
            $name = sprintf('Telegram account ...%s of @%s', is_string($row['account'] ?? null) ? $row['account'] : '?', is_string($row['username'] ?? null) ? $row['username'] : '?');

            yield new Check($name, static fn (): string => match (true) {
                $row['paused'] === true => throw Finding::problem('It is paused, so customers who write to it get no answer. On that phone, open the chatbot settings of Telegram Business and allow the bot to reply.'),
                $row['pending'] === true => throw Finding::problem('It waits for more than 10 minutes until somebody confirms it, and messages to it are not taken in. Confirm or reject it in the admin screens.'),
                $row['revoked'] === true => throw Finding::problem('It is disconnected, so messages to it do not arrive. Connect the bot again on that phone.'),
                default => 'connected, or just being connected',
            }, 'Could not read its state. Check the database lines above.');
        }
    }

    private function webhook(string $ciphertext): string
    {
        $token = $this->encrypter->decrypt($ciphertext, false);

        try {
            $info = $this->api->call(is_string($token) ? $token : '', 'getWebhookInfo');
        } catch (TelegramApiError) {
            throw Finding::problem('Telegram refuses the bot token. Connect the bot again with a new token from BotFather.');
        }

        $url = is_string($info['url'] ?? null) ? $info['url'] : '';
        // The address contains the bot's secret route: say whether it is ours, never print it.
        if (! str_starts_with($url, rtrim(config()->string('telegram.webhook_base'), '/').'/')) {
            throw Finding::problem($url === '' ? 'Telegram has no address for this bot. Connect the bot again.' : 'Telegram sends this bot\'s messages to a different address. Connect the bot again.');
        }

        $waiting = is_numeric($info['pending_update_count'] ?? null) ? (int) $info['pending_update_count'] : 0;
        $errorAt = is_numeric($info['last_error_date'] ?? null) ? (int) $info['last_error_date'] : 0;
        if ($waiting >= 100) {
            throw Finding::problem("Telegram cannot deliver: {$waiting} messages are waiting.");
        }
        if ($errorAt > Carbon::now()->subHour()->getTimestamp()) {
            throw Finding::warning("Telegram had trouble delivering in the last hour ({$waiting} messages waiting).");
        }

        return "receives messages, {$waiting} waiting";
    }
}
