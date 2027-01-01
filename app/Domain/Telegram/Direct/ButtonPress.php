<?php

declare(strict_types=1);

namespace App\Domain\Telegram\Direct;

use App\Domain\Conversations\Storage\ConversationRepository;
use App\Domain\Telegram\Api\TelegramApi;
use App\Domain\Telegram\Api\TelegramApiError;
use App\Domain\Telegram\Api\TelegramTransportError;
use App\Models\Conversation;
use App\Models\TelegramBot;
use Closure;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * FR-14: a pressed inline button. The first thing Telegram hears is the ACK, within its second; what
 * the button does follows through the lane.
 *
 * WHAT A BUTTON MAY SAY (SEC-05: its data is untrusted input and never run as it stands):
 *   `{flow key}:{ts}:{mac}`  signed, 15 minutes, once (SEC-06). The flow key is
 *       - `~3`: the third choice of the message the button hangs on. What that is stands in our
 *         own row (Offers), not in the data;
 *       - any other word: a key of `telegram_flow_targets` for this bot.
 *   `csat:{token}:{score}`   a survey. The token is the survey's own secret (Doc 12 SEC-05), it must
 *       belong to this chat, and the survey's rules decide until when (72 hours, one answer).
 *
 * Anything else, a key nobody registered included, gets the neutral toast and a log line.
 */
final class ButtonPress
{
    /** In front of a choice's number; no operator key can start with it. */
    public const CHOICE = '~';

    /** How many presses of one message are remembered to answer each once (C-09). */
    private const REMEMBERED = 20;

    public function __construct(
        private readonly CallbackNonce $nonces,
        private readonly TelegramApi $api,
        private readonly ConversationRepository $conversations,
        private readonly Offers $offers,
        private readonly CustomerLanguage $languages,
        private readonly BotTurn $turn,
    ) {}

    /**
     * @param  array<array-key, mixed>  $callback  Telegram's callback_query
     * @param  string  $press  names this press: the bot and the update
     */
    public function handle(string $botId, array $callback, string $press): void
    {
        $data = is_string($callback['data'] ?? null) ? $callback['data'] : '';
        $message = is_array($callback['message'] ?? null) ? $callback['message'] : [];
        $chatId = is_array($message['chat'] ?? null) && is_scalar($message['chat']['id'] ?? null) ? (string) $message['chat']['id'] : '';
        $telegramId = is_scalar($message['message_id'] ?? null) ? (string) $message['message_id'] : '';
        $conversation = $chatId === '' ? null : $this->conversations->find('telegram', $botId, $chatId);

        if (str_starts_with($data, SurveyPrompt::BUTTON)) {
            $this->score($botId, $callback, $conversation, $data, $press);

            return;
        }

        $verdict = $this->nonces->validate($botId, $data, time(), $chatId.'/'.$telegramId, $press);
        $act = $verdict['valid'] ? $this->actOf($botId, $conversation, (string) $verdict['flow_key'], $telegramId) : null;

        $this->acknowledge($botId, $callback, $act === null ? $this->neutral($conversation) : null);

        if ($act === null) {
            $this->refused($botId, $verdict['reason'] ?? 'unknown_key');

            return;
        }
        if ($conversation !== null) {
            $this->once($conversation, $telegramId, $press, $act);
        }
    }

    /**
     * What this key does, or null for a key that means nothing here.
     *
     * @return (Closure(Conversation, string): void)|null
     */
    private function actOf(string $botId, ?Conversation $conversation, string $flowKey, string $telegramId): ?Closure
    {
        if (str_starts_with($flowKey, self::CHOICE)) {
            $offer = $conversation === null ? null : $this->offers->byTelegramId($conversation, $telegramId);
            $n = (int) substr($flowKey, strlen(self::CHOICE));

            return $offer === null || ! isset($offer['choices'][$n - 1])
                ? null
                : function (Conversation $locked, string $key) use ($offer, $n): void {
                    $this->turn->choose($locked, $offer, $n, $key, null);
                };
        }

        return DB::table('telegram_flow_targets')->where('bot_id', $botId)->where('key', $flowKey)->exists()
            ? function (Conversation $locked, string $key) use ($flowKey): void {
                $this->turn->target($locked, $flowKey, $key, null);
            }
        : null;
    }

    /** @param array<array-key, mixed> $callback */
    private function score(string $botId, array $callback, ?Conversation $conversation, string $data, string $press): void
    {
        [, $token, $score] = explode(':', $data) + ['', '', ''];
        $state = 'unknown';

        if ($conversation !== null && in_array((int) $score, SurveyPrompt::SCORES, true)) {
            // Here the answer comes first: it is one short write, and the toast tells what became of it.
            $this->inChat($conversation, function (Conversation $locked) use (&$state, $token, $score, $press): void {
                $promptId = DB::table('messages')->where('conversation_id', $locked->identifier())->where('direction', 'out')
                    ->whereRaw("channel_meta->'csat'->>'token' = ?", [$token])->value('id');
                $state = is_string($promptId)
                    ? $this->turn->score($locked, $promptId, $token, (int) $score, self::key($press))
                    : 'unknown';
            });
        }

        $language = $conversation === null ? 'en' : $this->languages->of($conversation);
        $this->acknowledge($botId, $callback, match ($state) {
            'scored', 'same', 'locked' => (string) __('telegram.bot.survey_saved', [], $language),
            'window_closed' => (string) __('workflow.csat.window_closed', [], $language),
            default => $this->neutral($conversation),
        });
        if (! in_array($state, ['scored', 'same', 'locked', 'window_closed'], true)) {
            $this->refused($botId, 'survey_'.$state);
        }
    }

    /**
     * The act and the memory of it are one transaction: a job that runs a second time finds its
     * press and stops.
     *
     * @param  Closure(Conversation, string): void  $act
     */
    private function once(Conversation $conversation, string $telegramId, string $press, Closure $act): void
    {
        $this->inChat($conversation, function (Conversation $locked) use ($telegramId, $press, $act): void {
            // A press comes from the bot's own chat: the answer goes there, also when the customer
            // last wrote to the support account (Doc 05 FR-11, the line used last).
            $this->conversations->recordBusinessConnection($locked, null);

            $offer = $this->offers->byTelegramId($locked, $telegramId);
            if ($offer !== null) {
                $pressed = DB::table('messages')->where('id', $offer['id'])->selectRaw("channel_meta->'bot'->'pressed' AS pressed")->value('pressed');
                $pressed = is_string($pressed) ? json_decode($pressed, true) : null;
                $pressed = is_array($pressed) ? array_values($pressed) : [];
                if (in_array($press, $pressed, true)) {
                    return;
                }
                DB::update("UPDATE messages SET channel_meta = jsonb_set(channel_meta, '{bot,pressed}', ?::jsonb) WHERE id = ?",
                    [json_encode(array_slice([...$pressed, $press], -self::REMEMBERED), JSON_THROW_ON_ERROR), $offer['id']]);
            }
            $act($locked, self::key($press));
        });
    }

    /** @param Closure(Conversation): void $work */
    private function inChat(Conversation $conversation, Closure $work): void
    {
        try {
            DB::transaction(function () use ($conversation, $work): void {
                $locked = Conversation::query()->whereKey($conversation->identifier())->lockForUpdate()->first();
                if ($locked !== null && ! $locked->isBlocked()) {
                    $work($locked);
                }
            });
        } catch (DomainException $refused) {
            if (! str_starts_with($refused->getMessage(), 'customer_blocked')) {
                throw $refused;
            }
        }
    }

    private static function key(string $press): string
    {
        return 'tgcb:'.$press;
    }

    private function neutral(?Conversation $conversation): string
    {
        return (string) __('telegram.callback.neutral_toast', [], $conversation === null ? null : $this->languages->of($conversation));
    }

    /** @param array<array-key, mixed> $callback */
    private function acknowledge(string $botId, array $callback, ?string $toast): void
    {
        $callbackId = is_string($callback['id'] ?? null) ? $callback['id'] : '';
        $token = TelegramBot::query()->find($botId)?->bot_token;
        if (! is_string($token) || $callbackId === '') {
            return;
        }

        try {
            $this->api->call($token, 'answerCallbackQuery', ['callback_query_id' => $callbackId] + ($toast === null ? [] : ['text' => $toast]));
        } catch (TelegramApiError|TelegramTransportError) {
            // Best-effort ACK: the 1 s budget means we never retry-loop here.
        }
    }

    private function refused(string $botId, string $reason): void
    {
        Log::info('telegram callback refused', [
            'metric' => 'telegram.callback.rejected',
            'reason' => $reason,
            'bot_id' => $botId,
        ]);
    }
}
