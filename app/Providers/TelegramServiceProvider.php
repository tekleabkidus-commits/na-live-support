<?php

declare(strict_types=1);

namespace App\Providers;

use App\Domain\Telegram\Api\TelegramApi;
use App\Domain\Telegram\Api\TelegramBotApi;
use App\Support\Egress\EgressGuard;
use Illuminate\Support\ServiceProvider;

/**
 * Doc 05 wiring (ADR 0012).
 *
 * THE proxy pin lives here and only here: the Guzzle client is constructed
 * with the egress proxy on its options, so every TelegramBotApi request
 * rides it and no call site can opt out (SEC-07; the S23 broken-proxy test
 * pins the absence of a direct-egress fallback). Where no proxy can run, EgressGuard
 * refuses inside the app instead (ADR 0030).
 */
final class TelegramServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(TelegramBotApi::class, static function (\Illuminate\Contracts\Foundation\Application $app): TelegramBotApi {
            /** @var string $proxy */
            $proxy = config('telegram.egress_proxy');
            /** @var string $apiBase */
            $apiBase = config('telegram.api_base');
            $timeout = config('telegram.timeout_seconds');
            $connectTimeout = config('telegram.connect_timeout_seconds');

            return new TelegramBotApi(
                http: $app->make(EgressGuard::class)->client([
                    'proxy' => $proxy,
                    'timeout' => is_numeric($timeout) ? (int) $timeout : 30,
                    'connect_timeout' => is_numeric($connectTimeout) ? (int) $connectTimeout : 10,
                ]),
                apiBase: $apiBase,
            );
        });

        $this->app->alias(TelegramBotApi::class, TelegramApi::class);
    }

    public function boot(): void
    {
        // BR-05: the window may be made shorter and never longer than Telegram has been seen to allow.
        \App\Support\Settings\SettingsRepository::registerWriteGuard('telegram.business.window_hours', function (mixed $hours): void {
            $most = app(\App\Domain\Telegram\Window\WindowObservations::class)->mostHours();
            if ($most !== null && is_int($hours) && $hours > $most) {
                throw \Illuminate\Validation\ValidationException::withMessages(['value' => __('telegram.error.window_learned', ['hours' => $most])]);
            }
        });

        // The FIRST REAL channel registration (T-01/T-02): one adapter for
        // channel 'telegram' on the constitutional telegram-in/out families.
        // Channel-level capability envelope per T-01; per-conversation
        // none/duration nuance is Doc 05 window logic (step 8). The OUTBOUND
        // per-message token resolution wires at step 7 — until then a send
        // through this instance answers FS-03's credentials_unavailable
        // (retryable), never a wrong-bot token.
        $this->app->make(\App\Domain\Conversations\Adapters\AdapterRegistry::class)->register(
            'telegram',
            new \App\Domain\Telegram\TelegramAdapter(
                api: $this->app->make(TelegramApi::class),
                capabilities: new \App\Domain\Conversations\Adapters\Capabilities(
                    maxText: 4096,
                    mediaTypes: ['photo', 'voice', 'video', 'audio', 'document', 'sticker'],
                    supportsTyping: true,
                    supportsEdit: true,
                    supportsDelete: true,
                    supportsButtons: true,
                    replyWindow: \App\Domain\Conversations\Adapters\ReplyWindow::duration(86_400),
                ),
                botKey: '',
                // S23 step 7: outbound token resolves PER SEND from the
                // message's bot_id (the outbound lane carries channel_ref_id
                // into channelMeta — the Doc 04 seam). No bot context → FS-03
                // credentials_unavailable (retryable), never a wrong-bot token.
                tokenResolver: function (array $channelMeta): string {
                    $botId = $channelMeta['bot_id'] ?? null;
                    if (! is_string($botId) || $botId === '') {
                        throw new \RuntimeException('no bot_id in outbound context (FS-03 posture).');
                    }
                    $bot = \App\Models\TelegramBot::query()->find($botId);
                    $token = $bot?->bot_token;
                    if (! is_string($token)) {
                        throw new \RuntimeException('bot has no stored token (FS-03 posture: retryable).');
                    }

                    return $token;
                },
                rateLimiterResolver: fn (): \App\Domain\Telegram\Outbound\TelegramRateLimiter => $this->app->make(\App\Domain\Telegram\Outbound\TelegramRateLimiter::class),
                openFile: fn (string $storageKey) => $this->app->make(\App\Domain\Conversations\Media\MediaStore::class)->read($storageKey, 'clean'),
                callbackData: static fn (string $botId, string $flowKey): string => app(\App\Domain\Telegram\Direct\CallbackNonce::class)->make($botId, $flowKey, time()),
            ),
            'telegram-in',
            'telegram-out',
        );

        // A-27: the owner-phone author resolver (T-03) — server-side
        // authority check inside; null (customer) for everything else.
        $this->app->make(\App\Domain\Conversations\Inbound\InboundAuthorResolvers::class)
            ->register('telegram', function (\App\Domain\Conversations\Adapters\NormalizedInbound $inbound): ?\App\Domain\Conversations\Inbound\InboundAuthor {
                return $this->app->make(\App\Domain\Telegram\OwnerPhoneAuthor::class)->resolve($inbound);
            });

        // FR-10: the customer wrote on a line that works — the "channel unreachable" mark ends.
        // FR-25/FR-27: and the bot's self-service says whether this message is for it (ADR 0082).
        $this->app->make(\App\Domain\Conversations\Inbound\CustomerMessageHooks::class)
            ->register('telegram', function (\App\Models\Conversation $conversation, \App\Domain\Conversations\Adapters\NormalizedInbound $inbound, \App\Models\Message $message): void {
                $connectionId = $inbound->channelMeta['connection_id'] ?? null;
                if (is_string($connectionId) && $connectionId !== '') {
                    $this->app->make(\App\Domain\Telegram\Connections\ChannelUnreachableWriter::class)->onCustomerMessage($conversation, $connectionId);
                }
                $this->app->make(\App\Domain\Telegram\Direct\IntentReader::class)->take($conversation, $inbound, $message);
            });
        $this->app->make(\App\Domain\Conversations\Inbound\SelfService::class)
            ->register('telegram', static function (string $messageId): void {
                app(\App\Domain\Telegram\Direct\BotTurn::class)->answer($messageId);
            });

        // Doc 04 FS-05: an update parked by the router goes back through the router, and every parked
        // message goes in on the connection its account has today.
        $this->app->make(\App\Domain\Conversations\Inbound\InboundEntryPoints::class)
            ->register('telegram',
                static fn (string $botId, array $payload): \App\Jobs\Telegram\RouteTelegramUpdate => \App\Jobs\Telegram\RouteTelegramUpdate::fromParked($botId, $payload),
                static fn (string $botId, array $payload): array => \App\Jobs\Telegram\RouteTelegramUpdate::onLineOfToday($botId, $payload));
        // Doc 05 FR-12: a reconnected account is still the same line.
        $this->app->make(\App\Domain\Conversations\Inbound\ConnectionLines::class)
            ->register('telegram', static fn (string $botId, string $connectionId): array => app(\App\Domain\Telegram\Connections\AccountLines::class)->idsOf($botId, $connectionId));

        // A-26: the telegram-file resolver — the opaque persisted reference
        // becomes a fetchable URL PER FETCH ATTEMPT, inside the chain's own
        // try. The tokened URL is a LOCAL here and nowhere else (T-07).
        // Telegram's own refusals classify per A-26 condition 3:
        // "file is too big" (the 20 MB bot ceiling, EC-07) -> MediaTooLarge
        // (terminal reject through the chain's existing door); anything
        // else -> RuntimeException (the hold/retry door).
        $this->app->make(\App\Domain\Conversations\Media\SourceUrlResolvers::class)
            ->register('telegram-file', function (string $reference): string {
                if (preg_match('~^telegram-file:([0-9a-f-]{36})/(.+)$~', $reference, $m) !== 1) {
                    throw new \RuntimeException('malformed telegram-file reference');
                }

                $bot = \App\Models\TelegramBot::query()->findOrFail($m[1]);
                $token = $bot->bot_token;
                if (! is_string($token)) {
                    throw new \RuntimeException('bot has no stored token (FS-03 posture: retryable)');
                }

                /** @var TelegramApi $api */
                $api = $this->app->make(TelegramApi::class);

                try {
                    $file = $api->call($token, 'getFile', ['file_id' => $m[2]]);
                } catch (\App\Domain\Telegram\Api\TelegramApiError $e) {
                    if (str_contains(strtolower($e->description), 'too big')) {
                        // EC-07 -> the chain's terminal-reject door. The cap
                        // communicated is Telegram's own 20 MB bot ceiling.
                        throw new \App\Domain\Conversations\Media\MediaTooLarge(20 * 1024 * 1024);
                    }

                    throw new \RuntimeException('getFile refused: '.$e->description, previous: $e);
                }

                $path = $file['file_path'] ?? null;
                if (! is_string($path) || $path === '') {
                    throw new \RuntimeException('getFile answered without file_path');
                }

                return $api->fileUrl($token, $path);
            });
    }
}
