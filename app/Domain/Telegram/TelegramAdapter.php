<?php

declare(strict_types=1);

namespace App\Domain\Telegram;

use App\Domain\Conversations\Adapters\AdapterError;
use App\Domain\Conversations\Adapters\AdapterHealth;
use App\Domain\Conversations\Adapters\Capabilities;
use App\Domain\Conversations\Adapters\CarriesFiles;
use App\Domain\Conversations\Adapters\ChannelAdapter;
use App\Domain\Conversations\Adapters\DeliverableKind;
use App\Domain\Conversations\Adapters\DeliveryFailureReason;
use App\Domain\Conversations\Adapters\InboundSender;
use App\Domain\Conversations\Adapters\LimitsRevisions;
use App\Domain\Conversations\Adapters\NormalizedInbound;
use App\Domain\Conversations\Adapters\OutboundMessage;
use App\Domain\Conversations\Adapters\RemembersDeletions;
use App\Domain\Conversations\Adapters\SendResult;
use App\Domain\Conversations\Adapters\SplitsLongText;
use App\Domain\Conversations\Adapters\SupportsDelete;
use App\Domain\Conversations\Adapters\SupportsEdit;
use App\Domain\Conversations\Adapters\SupportsTyping;
use App\Domain\Conversations\Adapters\WordsHandoff;
use App\Domain\Conversations\Adapters\WordsSurvey;
use App\Domain\Conversations\Messages\MessageKind;
use App\Domain\Telegram\Api\TelegramApi;
use App\Domain\Telegram\Api\TelegramApiError;
use App\Domain\Telegram\Api\TelegramFile;
use App\Domain\Telegram\Api\TelegramTransportError;
use App\Domain\Telegram\Direct\OperatorTexts;
use App\Domain\Telegram\Direct\SurveyPrompt;
use App\Domain\Telegram\Inbound\ContentLine;
use App\Domain\Telegram\Inbound\EarlyDeletions;
use App\Models\Conversation;
use App\Models\Message;
use Carbon\CarbonImmutable;
use Closure;
use DomainException;
use InvalidArgumentException;
use Throwable;

/**
 * THE FIRST REAL ChannelAdapter (Doc 05 T-01; Doc 04 FR-08's frozen contract;
 * R-16 made real). Everything Telegram-peculiar lives HERE; the core is
 * consumed through its existing doors and touched by ZERO files in this
 * module (SS-04's diff assertion; A-20/A-22's ruled edits are the enumerated
 * exceptions and live outside this directory).
 *
 * - Capabilities are INJECTED per bot mode (T-01's declared set — business
 *   carries ReplyWindow::duration, direct carries none; one adapter, one
 *   class, never two code paths, FR-05).
 * - The bot token resolves per call through a closure onto the registry
 *   (T-02: no per-bot deploys); resolution failure maps to FS-03's
 *   credentials_unavailable, retryable, with no fallback storage by design.
 * - handleWebhook normalizes MESSAGE-BEARING updates only. Non-message
 *   updates (business_connection, my_chat_member, callback_query) cannot
 *   produce a NormalizedInbound and route adapter-side BEFORE this door
 *   (S23 plan, inherited row 3) — receiving one here throws.
 * - STEP-3 SKELETON BOUNDARY, stated: text normalization only; media-bearing
 *   updates throw until the FR-13 mapping lands with the media chain
 *   (step 5) — the webhook route does not exist before step 4, so no real
 *   traffic can reach the gap.
 * - Telegram's `date` is METADATA (EC-13/ADR 0010): preserved exact in
 *   occurredAt/channel_meta, never an ordering input.
 */
final class TelegramAdapter implements CarriesFiles, ChannelAdapter, LimitsRevisions, RemembersDeletions, SplitsLongText, SupportsDelete, SupportsEdit, SupportsTyping, WordsHandoff, WordsSurvey
{
    /** The Bot API's own limits for a file that a bot uploads. */
    private const MAX_CAPTION = 1024;

    private const MAX_FILE_BYTES = 50 * 1024 * 1024;

    private const MAX_PHOTO_BYTES = 10 * 1024 * 1024;

    /** Telegram lets a bot take a message back for 48 hours; the edit is offered as long (B12-S02). */
    private const REVISABLE_SECONDS = 48 * 3600;

    /** Telegram's cap for the data of one inline button (T-05). */
    private const CALLBACK_BYTES = 64;

    /**
     * @param  Closure(array<string, mixed>): string  $tokenResolver
     * @param  Closure(): (Outbound\TelegramRateLimiter|null)|null  $rateLimiterResolver
     * @param  (Closure(string): resource)|null  $openFile  the bytes behind a storage key
     * @param  (Closure(string, string): string)|null  $callbackData  (bot id, flow key) → the signed, single-use data
     *                                                                of a button (T-05), made at the moment of the
     *                                                                send: its 15 minutes start when the customer gets it
     */
    public function __construct(
        private readonly TelegramApi $api,
        private readonly Capabilities $capabilities,
        private readonly string $botKey,
        private readonly Closure $tokenResolver,
        // A LAZY resolver, not the limiter itself: eager instantiation at
        // provider-boot resolved the container graph on every request and
        // perturbed the volatile-Redis-outage tests (WebhookHmac/Quota).
        // Resolved only when a real send needs it.
        private readonly ?Closure $rateLimiterResolver = null,
        private readonly ?Closure $openFile = null,
        private readonly ?Closure $callbackData = null,
    ) {}

    public function applyEarlyDeletion(string $channelRefId, string $externalChatId, Message $message, Closure $delete): bool
    {
        $line = $message->channel_meta['connection_id'] ?? null;

        return is_string($line) && is_string($message->external_message_id)
            && app(EarlyDeletions::class)->apply($channelRefId, $externalChatId, $message->external_message_id, $line, $delete);
    }

    public function handleWebhook(array $raw): NormalizedInbound
    {
        // S23 step 5: production traffic arrives as the router's ENVELOPE
        // {bot, update, owner_phone?}; the conformance suite drives flat
        // updates (constructor botKey). Same door, one code path.
        $update = is_array($raw['update'] ?? null) ? $raw['update'] : $raw;
        $botKey = is_string($raw['bot'] ?? null) && $raw['bot'] !== '' ? $raw['bot'] : $this->botKey;
        $ownerPhone = ($raw['owner_phone'] ?? null) === true;

        $message = $update['message'] ?? $update['business_message']
            ?? $update['edited_message'] ?? $update['edited_business_message'] ?? null;
        $updateId = $update['update_id'] ?? null;

        if (! is_array($message) || ! is_int($updateId)) {
            throw new InvalidArgumentException(
                'not a message-bearing Telegram update — lifecycle updates route adapter-side before this door (Doc 05 plan row 3).',
            );
        }

        [$kind, $body, $media] = $this->mapContent($message, $botKey);

        $from = is_array($message['from'] ?? null) ? $message['from'] : [];
        $chat = is_array($message['chat'] ?? null) ? $message['chat'] : [];
        $date = is_int($message['date'] ?? null) ? $message['date'] : 0;

        $chatId = $chat['id'] ?? null;
        $messageId = $message['message_id'] ?? null;
        $fromId = $from['id'] ?? null;

        $replyTo = null;
        $replyMessage = $message['reply_to_message'] ?? null;
        if (is_array($replyMessage) && is_scalar($replyMessage['message_id'] ?? null)) {
            $replyTo = (string) $replyMessage['message_id'];
        }

        // FR-11: `from` wrote it. A Business chat is a private one, and Telegram names it by the OTHER person: its id is
        // that person's id, its names are that person's (Doc 08 FR-10, the identity that anchors the chat).
        $isBusiness = is_string($message['business_connection_id'] ?? null) && is_int($chatId) && $chatId > 0;

        return new NormalizedInbound(
            externalChatId: is_scalar($chatId) ? (string) $chatId : '',
            externalMessageId: is_scalar($messageId) ? (string) $messageId : '',
            sender: $this->person($from),
            kind: $kind,
            body: $body,
            media: $media,
            replyToExternalMessageId: $replyTo,
            channelMeta: [
                'telegram_date' => $date,
                'message_id' => is_scalar($messageId) ? $messageId : null,
                'entities' => is_array($message['entities'] ?? null) ? $message['entities'] : [],
                'connection_id' => is_string($message['business_connection_id'] ?? null)
                    ? $message['business_connection_id']
                    : null,
                // T-03/FR-11: router-detected owner-phone marker — the
                // attribution CONTRACT gap is escalated at the step-5
                // checkpoint; the detection is proven here regardless.
                'owner_phone' => $ownerPhone,
                // FR-12: null = the original. Orders an update that is tried again late.
                'edit_date' => is_int($message['edit_date'] ?? null) ? $message['edit_date'] : null,
            ],
            occurredAt: CarbonImmutable::createFromTimestamp($date, 'UTC'),
            dedupeKey: sprintf('%s:%d', $botKey, $updateId), // FR-11
            counterpart: $isBusiness && $chatId !== $fromId ? $this->person($chat, selfReported: false) : null,
        );
    }

    /**
     * A user or a private chat: Telegram gives both the same fields.
     *
     * @param  array<array-key, mixed>  $who
     */
    private function person(array $who, bool $selfReported = true): InboundSender
    {
        $id = is_scalar($who['id'] ?? null) ? (string) $who['id'] : null;
        $name = trim(implode(' ', array_filter([
            is_string($who['first_name'] ?? null) ? $who['first_name'] : null,
            is_string($who['last_name'] ?? null) ? $who['last_name'] : null,
        ])));

        return new InboundSender(
            externalUserId: $id ?? '',
            display: $name !== '' ? $name : 'telegram:'.($id ?? 'unknown'),
            username: is_string($who['username'] ?? null) ? $who['username'] : null,
            selfReported: $selfReported,
        );
    }

    public function send(OutboundMessage $message): SendResult
    {
        $context = $message->channelMeta;
        if ($message->payload->body !== null && mb_strlen($message->payload->body) > $this->capabilities->maxText) {
            return SendResult::failed(new AdapterError(DeliveryFailureReason::InvalidContent));
        }

        if ($message->payload->kind !== DeliverableKind::Text && ! $this->capabilities->allowsMediaKind($message->payload->kind)) {
            return SendResult::failed(new AdapterError(DeliveryFailureReason::InvalidContent));
        }

        if ($message->payload->media !== [] && $message->payload->body !== null && ! $this->captionFits($message->payload->body)) {
            return SendResult::failed(new AdapterError(DeliveryFailureReason::InvalidContent));
        }

        try {
            $token = ($this->tokenResolver)($context);
        } catch (Throwable) {
            // FS-03: credentials unavailable is retryable and has NO fallback
            // storage path by design.
            return SendResult::failed(new AdapterError(DeliveryFailureReason::CredentialsUnavailable));
        }

        // FR-20/T-08: the send buckets gate here. A refusal is retryable
        // rate_limited — the lane waits in queued, never drops (FR-20).
        $botId = is_string($context['bot_id'] ?? null) ? $context['bot_id'] : $this->botKey;
        $rateLimiter = $this->rateLimiterResolver !== null ? ($this->rateLimiterResolver)() : null;
        if ($rateLimiter instanceof Outbound\TelegramRateLimiter
            && ! $rateLimiter->allow($botId, $message->externalChatId, (float) (hrtime(true) / 1_000_000_000))) {
            return SendResult::failed(new AdapterError(DeliveryFailureReason::RateLimited, 0)); // 0: Telegram was not asked
        }

        try {
            $call = $this->sendCall($message);
        } catch (Throwable) {
            return SendResult::failed(new AdapterError(DeliveryFailureReason::FileUnavailable)); // Telegram was not asked
        }

        try {
            $result = $this->api->call($token, ...$call);

            $externalId = $result['message_id'] ?? null;

            return SendResult::sent(is_scalar($externalId) ? (string) $externalId : null);
        } catch (TelegramApiError|TelegramTransportError $e) {
            // The Bot API has no idempotency key: when the answer was lost, sending again
            // could be a second copy of the same message (ADR 0025).
            $classified = $e instanceof TelegramTransportError && $e->mayHaveArrived
                ? new AdapterError(DeliveryFailureReason::DeliveryUnknown)
                : ErrorClassifier::classify($e, is_int($context['window_seconds_left'] ?? null) ? $context['window_seconds_left'] : null);
            // R-05: a 429 feeds the adaptive slowdown penalty.
            if ($rateLimiter instanceof Outbound\TelegramRateLimiter && $e instanceof TelegramApiError && $e->httpStatus === 429) {
                $rateLimiter->penalize($botId);
            }

            return SendResult::failed($classified);
        }
    }

    public function captionFits(string $caption): bool
    {
        // Counted as Telegram counts: an emoji is two.
        return intdiv(strlen(mb_convert_encoding($caption, 'UTF-16LE', 'UTF-8')), 2) <= self::MAX_CAPTION;
    }

    public function maxFileBytes(): int
    {
        return self::MAX_FILE_BYTES;
    }

    /** The Bot API takes a few formats as photo, video and audio; everything else reaches the customer as a file. */
    public function kindOfFile(string $mime, int $bytes, ?int $width, ?int $height): DeliverableKind
    {
        $photoFits = $width !== null && $height !== null && min($width, $height) > 0
            && $width + $height <= 10_000 && max($width, $height) / min($width, $height) <= 20 && $bytes <= self::MAX_PHOTO_BYTES;

        return match (true) {
            in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true) && $photoFits => DeliverableKind::Photo,
            $mime === 'video/mp4' => DeliverableKind::Video,
            in_array($mime, ['audio/mpeg', 'audio/mp4'], true) => DeliverableKind::Audio,
            default => DeliverableKind::Document,
        };
    }

    public function revisableForSeconds(): int
    {
        return self::REVISABLE_SECONDS;
    }

    /** FR-16. */
    public function splitText(string $text, string $language): array
    {
        return array_column(Outbound\MessageSplitter::split($text, $this->capabilities->maxText, $language), 'text');
    }

    /** Doc 09 FR-12 / FR-28. Resolved per call: the texts belong to the company of this job. */
    public function handoffText(Conversation $conversation, string $language): ?string
    {
        return app(OperatorTexts::class)->handoff($conversation, $language);
    }

    /** Doc 12 FR-25. */
    public function surveyPrompt(Conversation $conversation, string $token): ?array
    {
        return app(SurveyPrompt::class)->for($conversation, $token);
    }

    public function capabilities(): Capabilities
    {
        return $this->capabilities;
    }

    public function health(): AdapterHealth
    {
        // The real webhook/rollup health view is FR-29's (step 11); the
        // contract answer is always shaped.
        return AdapterHealth::ok();
    }

    public function sendTyping(string $externalChatId, array $channelMeta = []): void
    {
        if (! $this->capabilities->supportsTyping) {
            throw new DomainException('typing is not in this bot\'s declared capability set.');
        }

        try {
            $token = ($this->tokenResolver)($channelMeta);
            // FR-19: business_connection_id where applicable.
            $this->api->call($token, 'sendChatAction', ['chat_id' => $externalChatId, 'action' => 'typing'] + $this->connectionParams($channelMeta));
        } catch (Throwable) {
            // FR-19: typing is best-effort; failures (incl. no resolvable bot
            // context) are silently ignored.
        }
    }

    public function editMessage(string $externalChatId, string $externalMessageId, \App\Domain\Conversations\Adapters\DeliverablePayload $payload, array $channelMeta = []): SendResult
    {
        if (! $this->capabilities->supportsEdit) {
            return SendResult::failed(new AdapterError(DeliveryFailureReason::InvalidContent));
        }

        try {
            $token = ($this->tokenResolver)($channelMeta);
        } catch (Throwable) {
            return SendResult::failed(new AdapterError(DeliveryFailureReason::CredentialsUnavailable));
        }

        try {
            // The text under a file is its caption, and Telegram changes it with another method.
            [$method, $field] = $payload->media === [] ? ['editMessageText', 'text'] : ['editMessageCaption', 'caption'];
            $this->api->call($token, $method, [
                'chat_id' => $externalChatId,
                'message_id' => (int) $externalMessageId,
                $field => (string) $payload->body,
            ] + $this->connectionParams($channelMeta));

            return SendResult::sent($externalMessageId);
        } catch (TelegramApiError|TelegramTransportError $e) {
            if ($e instanceof TelegramApiError && str_contains(strtolower($e->description), 'message is not modified')) {
                return SendResult::sent($externalMessageId); // an earlier try did it, and its answer was lost
            }

            return SendResult::failed(ErrorClassifier::classify($e));
        }
    }

    public function deleteMessage(string $externalChatId, string $externalMessageId, array $channelMeta = []): SendResult
    {
        if (! $this->capabilities->supportsDelete) {
            return SendResult::failed(new AdapterError(DeliveryFailureReason::InvalidContent));
        }

        try {
            $token = ($this->tokenResolver)($channelMeta);
        } catch (Throwable) {
            return SendResult::failed(new AdapterError(DeliveryFailureReason::CredentialsUnavailable));
        }

        try {
            $connection = $this->connectionParams($channelMeta);

            if ($connection === []) {
                $this->api->call($token, 'deleteMessage', [
                    'chat_id' => $externalChatId,
                    'message_id' => (int) $externalMessageId,
                ]);
            } else {
                // The Bot API's deleteMessage takes no connection: a message sent on
                // behalf of a business account is deleted by its own method.
                $this->api->call($token, 'deleteBusinessMessages', $connection + [
                    'message_ids' => [(int) $externalMessageId],
                ]);
            }

            return SendResult::sent($externalMessageId);
        } catch (TelegramApiError|TelegramTransportError $e) {
            if ($e instanceof TelegramApiError && str_contains(strtolower($e->description), 'message to delete not found')) {
                return SendResult::sent($externalMessageId); // it is gone already
            }

            return SendResult::failed(ErrorClassifier::classify($e));
        }
    }

    /**
     * FR-13's inbound content mapping. Media items carry the OPAQUE A-26
     * reference `telegram-file:{bot}/{file_id}` — the tokened URL never
     * exists here (T-07); the chain resolves per fetch attempt.
     *
     * @param  array<array-key, mixed>  $message
     * @return array{0: MessageKind, 1: ?string, 2: list<\App\Domain\Conversations\Adapters\InboundMedia>}
     */
    private function mapContent(array $message, string $botKey): array
    {
        if (isset($message['text']) && is_string($message['text'])) {
            return [MessageKind::Text, $message['text'], []];
        }

        $caption = is_string($message['caption'] ?? null) ? $message['caption'] : null;
        $ref = fn (mixed $fileId): string => sprintf('telegram-file:%s/%s', $botKey, is_string($fileId) ? $fileId : '');
        $int = fn (mixed $v): ?int => is_int($v) ? $v : null;

        if (is_array($message['photo'] ?? null) && $message['photo'] !== []) {
            // FR-13: the LARGEST size (Telegram orders small→large).
            $sizes = array_values(array_filter($message['photo'], 'is_array'));
            $largest = $sizes[count($sizes) - 1];

            return [MessageKind::Photo, $caption, [new \App\Domain\Conversations\Adapters\InboundMedia(
                MessageKind::Photo, $ref($largest['file_id'] ?? ''), 'image/jpeg',
                $int($largest['file_size'] ?? null), $int($largest['width'] ?? null), $int($largest['height'] ?? null),
            )]];
        }

        foreach ([
            ['voice', MessageKind::Voice, 'audio/ogg'],
            ['video', MessageKind::Video, 'video/mp4'],
            ['video_note', MessageKind::Video, 'video/mp4'],
            ['audio', MessageKind::Audio, 'audio/mpeg'],
            ['document', MessageKind::Document, 'application/octet-stream'],
        ] as [$field, $mediaKind, $fallbackMime]) {
            $part = $message[$field] ?? null;
            if (! is_array($part)) {
                continue;
            }

            $mime = is_string($part['mime_type'] ?? null) ? $part['mime_type'] : $fallbackMime;

            return [$mediaKind, $caption, [new \App\Domain\Conversations\Adapters\InboundMedia(
                $mediaKind, $ref($part['file_id'] ?? ''), $mime,
                $int($part['file_size'] ?? null), $int($part['width'] ?? null), $int($part['height'] ?? null),
                $int($part['duration'] ?? null),
            )]];
        }

        if (is_array($message['sticker'] ?? null)) {
            $sticker = $message['sticker'];
            $animated = ($sticker['is_animated'] ?? false) === true || ($sticker['is_video'] ?? false) === true;

            // EC-10/FR-13: animated stickers store as-is; the static-thumb-v1
            // rendering (and its placeholder fallback) is the thumbnail
            // chain's job — a thumbnail failure never blocks the message.
            return [MessageKind::Sticker, $caption, [new \App\Domain\Conversations\Adapters\InboundMedia(
                MessageKind::Sticker, $ref($sticker['file_id'] ?? ''),
                $animated ? 'application/x-tgsticker' : 'image/webp',
                $int($sticker['file_size'] ?? null), $int($sticker['width'] ?? null), $int($sticker['height'] ?? null),
            )]];
        }

        // A contact card, a place, a poll…: Doc 05 maps them to no kind, so the agent reads a line.
        $line = ContentLine::for($message);
        if ($line !== null) {
            return [MessageKind::Text, $line, []];
        }

        // Telegram cannot express an internal note (BR-01/N-04); a message
        // with no customer content at all refuses here.
        throw new InvalidArgumentException('unmappable message content: no customer-content field this adapter maps.');
    }

    /**
     * FR-16: an act on a business conversation names its connection; a direct one
     * names nothing.
     *
     * @param  array<string, mixed>  $channelMeta
     * @return array<string, string>
     */
    private function connectionParams(array $channelMeta): array
    {
        $connectionId = $channelMeta['business_connection_id'] ?? null;

        return is_string($connectionId) && $connectionId !== '' ? ['business_connection_id' => $connectionId] : [];
    }

    /** @return array{0: string, 1: array<string, mixed>} [method, params] by payload kind (FR-16's mapping grows at step 7). */
    private function sendCall(OutboundMessage $message): array
    {
        $params = ['chat_id' => $message->externalChatId] + $this->connectionParams($message->channelMeta);

        if ($message->payload->kind === DeliverableKind::Text) {
            return ['sendMessage', $params + ['text' => (string) $message->payload->body] + $this->replyMarkup($message)];
        }

        [$method, $field] = match ($message->payload->kind) {
            DeliverableKind::Photo => ['sendPhoto', 'photo'],
            DeliverableKind::Voice => ['sendVoice', 'voice'],
            DeliverableKind::Audio => ['sendAudio', 'audio'],
            DeliverableKind::Video => ['sendVideo', 'video'],
            DeliverableKind::Document => ['sendDocument', 'document'],
            DeliverableKind::Sticker => ['sendSticker', 'sticker'],
        };

        // T-07: the bytes are uploaded. No address of our store, signed or not, is given to Telegram.
        $item = $message->payload->media[0];
        $openFile = $this->openFile ?? throw new DomainException('this adapter was given no way to open a file.');
        $params[$field] = new TelegramFile($openFile($item->storageKey), $item->fileName ?? basename($item->storageKey), $item->mime);

        return [$method, $params + ($message->payload->body === null ? [] : ['caption' => $message->payload->body])];
    }

    /**
     * What the customer can press (T-01: `supports_buttons: direct_only`). A message on behalf of a
     * business account gets none: its choices already stand as numbers in the text (FR-27).
     *
     * @return array<string, mixed>
     */
    private function replyMarkup(OutboundMessage $message): array
    {
        if ($this->connectionParams($message->channelMeta) !== []) {
            return [];
        }

        $botId = is_string($message->channelMeta['bot_id'] ?? null) ? $message->channelMeta['bot_id'] : $this->botKey;
        $buttons = [];
        foreach ($message->payload->buttons as $button) {
            if (isset($button['url'])) {
                $buttons[] = ['text' => $button['text'], 'url' => $button['url']];

                continue;
            }
            $data = $this->dataOf($botId, $button['value']);
            if ($data !== null) {
                $buttons[] = ['text' => $button['text'], 'callback_data' => $data];
            }
        }

        if ($buttons !== []) {
            // Five scores fit in one row; a choice with words gets a row of its own.
            $short = array_filter($buttons, static fn (array $button): bool => mb_strlen($button['text']) > 2) === [];

            return ['reply_markup' => ['inline_keyboard' => $short ? [$buttons] : array_map(static fn (array $button): array => [$button], $buttons)]];
        }

        if ($message->payload->keyboard === []) {
            return [];
        }

        return ['reply_markup' => [
            'keyboard' => array_map(
                static fn (array $row): array => array_map(static fn (string $label): array => ['text' => $label], $row),
                $message->payload->keyboard,
            ),
            'resize_keyboard' => true,
            'is_persistent' => true,
        ]];
    }

    /**
     * A survey button carries the survey's own token instead of a nonce: it stays valid for the
     * survey's 72 hours and may be pressed again within the hour (Doc 12 FR-25, SEC-05, EC-11).
     */
    private function dataOf(string $botId, string $value): ?string
    {
        if (str_starts_with($value, SurveyPrompt::BUTTON)) {
            $data = $value;
        } elseif ($this->callbackData === null || str_contains($value, ':')) {
            return null;
        } else {
            $data = ($this->callbackData)($botId, $value);
        }

        return strlen($data) <= self::CALLBACK_BYTES ? $data : null;
    }
}
