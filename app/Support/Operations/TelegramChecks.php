<?php

declare(strict_types=1);

namespace App\Support\Operations;

use App\Domain\Telegram\Api\TelegramApi;
use App\Domain\Telegram\Api\TelegramApiError;
use App\Domain\Telegram\Bots\BotProvisioner;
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
        yield from $this->inside();
        yield from $this->outside();
    }

    /**
     * What our own database says.
     *
     * @return iterable<Check>
     */
    public function inside(): iterable
    {
        yield new Check('Telegram', $this->address(...), 'Could not read the bots. Check the database lines above.');

        yield from $this->accounts();
    }

    /**
     * What Telegram says about each bot.
     *
     * @return iterable<Check>
     */
    public function outside(): iterable
    {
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
     * One line for each phone account that a person confirmed at some time (Doc 05 SEC-04).
     * Nobody else gets one: anybody can connect a public bot to a phone of their own. Telegram
     * gives a new connection for each reconnect, so the newest one that has not ended speaks for
     * the account. The line shows the end of the account's number, because its name is text a
     * stranger can choose.
     *
     * A disconnected phone calls for one day only: whether it was taken off on purpose cannot be
     * read anywhere, and then nobody would ever connect it again.
     *
     * @return iterable<Check>
     */
    private function accounts(): iterable
    {
        $rows = PlatformConnection::run(
            PlatformActor::PlatformConsole,
            'ADR 0026: ops:doctor reads the state of the Telegram connections',
            static fn (): array => DB::connection(PlatformConnection::NAME)->select(<<<'SQL'
                SELECT n.username, right(n.account_user_id::text, 4) AS account, n.state, extract(epoch FROM n.last_state_changed_at)::bigint AS changed,
                       n.state = 'pending' AND greatest(n.last_state_changed_at, n.started) < now() - interval '10 minutes' AS overdue,
                       n.last_state_changed_at > now() - interval '24 hours' AS recent,
                       EXISTS (SELECT 1
                                 FROM telegram_business_connections a
                                 JOIN telegram_bots ab ON ab.id = a.bot_id AND ab.status = 'active'
                                 JOIN tenants ta ON ta.id = a.tenant_id AND ta.state <> 'archived'
                                WHERE a.account_user_id = n.account_user_id AND a.state = 'active') AS works
                  FROM (SELECT DISTINCT ON (t.id, c.account_user_id)
                               t.id AS tenant_id, t.state_changed_at AS started, b.username, c.account_user_id, c.state, c.last_state_changed_at
                          FROM tenants t
                          JOIN telegram_bots b ON b.tenant_id = t.id AND b.status = 'active'
                          JOIN telegram_business_connections c ON c.tenant_id = t.id AND c.bot_id = b.id
                         WHERE t.state = 'active'
                         ORDER BY t.id, c.account_user_id, (c.state = 'revoked'), c.last_state_changed_at DESC, c.id DESC) n
                 WHERE EXISTS (SELECT 1 FROM telegram_business_connections o
                                WHERE o.tenant_id = n.tenant_id AND o.account_user_id = n.account_user_id AND o.confirmed_at IS NOT NULL)
                 ORDER BY n.username, n.account_user_id
                SQL),
        );

        foreach ($rows as $row) {
            $row = (array) $row;
            $name = sprintf('Telegram account ...%s of @%s', is_string($row['account'] ?? null) ? $row['account'] : '?', is_string($row['username'] ?? null) ? $row['username'] : '?');

            // The time of the last change: a new fault of the same account is told, although its line is open.
            $mark = is_numeric($row['changed'] ?? null) ? (int) $row['changed'] : 0;

            yield new Check($name, static fn (): string => match (true) {
                $row['state'] === 'paused' => throw Finding::problem('It is paused, so customers who write to it get no answer. On that phone, open the chatbot settings of Telegram Business and allow the bot to reply.', $mark),
                $row['overdue'] === true => throw Finding::problem('It was connected again and waits for more than 10 minutes until somebody confirms it. Messages to it are not taken in. Confirm or reject it in the admin screens.', $mark),
                $row['state'] === 'pending' => throw Finding::unclear('It was connected again. Messages to it are not taken in until somebody confirms it in the admin screens.'),
                $row['state'] === 'revoked' && $row['works'] !== true => throw $row['recent'] === true
                    ? Finding::problem('It was disconnected in the last 24 hours, so messages to it do not arrive. Connect the bot again on that phone. If it was taken off on purpose, there is nothing to do.', $mark)
                    : Finding::old('It is disconnected for more than 24 hours, so messages to it do not arrive. If that is not on purpose, connect the bot again on that phone.'),
                default => 'connected',
            }, 'Could not read its state. Check the database lines above.');
        }
    }

    private function webhook(string $ciphertext): string
    {
        $token = $this->encrypter->decrypt($ciphertext, false);

        try {
            $info = $this->api->call(is_string($token) ? $token : '', 'getWebhookInfo');
        } catch (TelegramApiError $e) {
            $says = 'operations.telegram.'.(BotProvisioner::isDeadToken($e) ? 'dead_token' : 'wrong_answer');

            throw Finding::problem((string) __($says, [], 'en'), amharic: (string) __($says, [], 'am'));
        }

        $base = config('telegram.webhook_base');
        if (! is_string($base) || $base === '') {
            throw Finding::unclear('Telegram answers, but our own address is not set. See the line "Telegram".');
        }
        $url = is_string($info['url'] ?? null) ? $info['url'] : '';
        // The address contains the bot's secret route: say whether it is ours, never print it.
        if (! str_starts_with($url, rtrim($base, '/').'/')) {
            throw Finding::problem($url === '' ? 'Telegram has no address for this bot. Connect the bot again.' : 'Telegram sends this bot\'s messages to a different address. Connect the bot again.');
        }

        $waiting = is_numeric($info['pending_update_count'] ?? null) ? (int) $info['pending_update_count'] : 0;
        $errorAt = is_numeric($info['last_error_date'] ?? null) ? (int) $info['last_error_date'] : 0;
        [$started, $over] = Limits::startedOver('telegram');
        if ($waiting >= $started) {
            throw Finding::problem("Telegram cannot deliver: {$waiting} messages are waiting.");
        }
        if ($waiting >= $over) {
            throw Finding::unclear("Telegram has many messages for this bot: {$waiting} are waiting. Look again in a minute.");
        }
        if ($errorAt > Carbon::now()->subHour()->getTimestamp()) {
            throw Finding::warning("Telegram had trouble delivering in the last hour ({$waiting} messages waiting).");
        }

        return "receives messages, {$waiting} waiting";
    }
}
