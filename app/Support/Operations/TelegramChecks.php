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
