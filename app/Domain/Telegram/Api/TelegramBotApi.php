<?php

declare(strict_types=1);

namespace App\Domain\Telegram\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\MultipartStream;
use JsonException;
use SensitiveParameter;

/**
 * The thin Telegram Bot API client (ADR 0012; Doc 05 T-02, SEC-07, T-07).
 *
 * Three properties this class exists to hold, in rank order:
 *
 *   1. PROXY-PINNED. The Guzzle client is constructed by the provider with
 *      the egress proxy from config on its OPTIONS — every request rides it
 *      and no method parameter can opt out. The broken-proxy test (S23
 *      sabotage #11) pins that a dead proxy means a dead client, never a
 *      quiet direct call.
 *   2. TOKEN AT CALL TIME (T-02). The token arrives per call from the bot
 *      registry and never lives on the instance, so one process serves every
 *      bot with no per-bot deploys. It is never interpolated into exception
 *      messages, log lines, or error payloads (T-07) — the NFR-06 scrubber
 *      is the backstop, not the mechanism.
 *   3. TYPED FAILURE. Telegram answering ok:false is TelegramApiError
 *      (error_code, description, retry-after when present); not reaching
 *      Telegram is TelegramTransportError. Step 7's FR-18 classifier maps
 *      BOTH into the frozen DeliveryFailureReason table — this class never
 *      classifies, it only reports faithfully.
 */
final class TelegramBotApi implements TelegramApi
{
    /** A file needs longer than a text; SendingReconciler calls a send stuck after 60 seconds. */
    private const UPLOAD_SECONDS = 50;

    public function __construct(
        private readonly Client $http,
        private readonly string $apiBase,
    ) {}

    /**
     * POST {api_base}/bot{token}/{method} and return Telegram's `result`. A parameter that is a
     * TelegramFile makes it a multipart request; its bytes are streamed.
     *
     * @param  array<string, mixed>  $params
     * @return array<array-key, mixed>
     *
     * @throws TelegramApiError when Telegram answers ok:false
     * @throws TelegramTransportError when Telegram cannot be reached
     */
    public function call(#[SensitiveParameter] string $botToken, string $method, array $params = []): array
    {
        $upload = $this->multipart($params);
        try {
            $response = $this->http->post(
                sprintf('%s/bot%s/%s', rtrim($this->apiBase, '/'), $botToken, $method),
                ($upload === null
                    ? ['json' => (object) $params]
                    : ['body' => $upload, 'headers' => ['Content-Type' => 'multipart/form-data; boundary='.$upload->getBoundary()], 'timeout' => self::UPLOAD_SECONDS])
                    + ['http_errors' => false] + $this->transportOptions($method),
            );
        } catch (GuzzleException $e) {
            // The exception chain may carry the request URL (which contains
            // the token) — TelegramTransportError re-states the failure
            // WITHOUT chaining it (T-07).
            throw TelegramTransportError::forMethod($method, $e::class, $this->scrubToken($e->getMessage(), $botToken), $this->mayHaveArrived($e, $upload?->getSize()));
        }

        $body = (string) $response->getBody();

        try {
            /** @var array<array-key, mixed> $decoded */
            $decoded = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            // An unreadable 2xx is Telegram having answered: the call may well have worked.
            $status = $response->getStatusCode();

            throw TelegramTransportError::forMethod($method, 'malformed-json', sprintf('HTTP %d, undecodable body', $status), $status >= 200 && $status < 300);
        }

        if (($decoded['ok'] ?? false) !== true) {
            throw TelegramApiError::fromResponse($method, $response->getStatusCode(), $decoded);
        }

        $result = $decoded['result'] ?? null;

        return is_array($result) ? $result : ['value' => $result];
    }

    /**
     * The download URL for a getFile file_path. THE URL IS A SECRET (T-07:
     * it contains the token) — it goes straight into the media fetcher and
     * is never persisted, logged, or returned to any UI.
     */
    public function fileUrl(#[SensitiveParameter] string $botToken, string $filePath): string
    {
        return sprintf('%s/file/bot%s/%s', rtrim($this->apiBase, '/'), $botToken, ltrim($filePath, '/'));
    }

    /**
     * cURL repeats a request BY ITSELF when a kept-open connection closes without answering —
     * and Telegram may already have delivered the first one. It does that only on a reused
     * connection, so a message always gets a new one (ADR 0025). The typing signal may repeat.
     *
     * @return array<string, mixed>
     */
    private function transportOptions(string $method): array
    {
        return str_starts_with($method, 'send') && $method !== 'sendChatAction'
            ? ['curl' => [CURLOPT_FRESH_CONNECT => true]]
            : [];
    }

    /**
     * Had the request started to leave when the connection failed? The exception CLASS cannot
     * say: Guzzle reports "refused" and "no answer for 30 s" as the same ConnectException.
     * cURL's own numbers can: `pretransfer_time` stays 0 until the proxy tunnel and TLS are up
     * and the request is about to be written. No numbers means no proof, so: maybe.
     *
     * A file that was cut off in the middle is proof too: Telegram acts on whole requests only.
     */
    private function mayHaveArrived(GuzzleException $e, ?int $uploadBytes = null): bool
    {
        $context = $e instanceof ConnectException || $e instanceof RequestException ? $e->getHandlerContext() : [];
        $pretransfer = $context['pretransfer_time'] ?? null;
        $uploaded = $context['size_upload'] ?? null;

        if (! is_numeric($pretransfer) || ! is_numeric($uploaded)) {
            return true;
        }

        if ($uploadBytes !== null && (float) $uploaded < $uploadBytes) {
            return false;
        }

        return (float) $pretransfer > 0.0 || (float) $uploaded > 0.0;
    }

    /** @param array<string, mixed> $params */
    private function multipart(array $params): ?MultipartStream
    {
        if (array_filter($params, static fn (mixed $value): bool => $value instanceof TelegramFile) === []) {
            return null;
        }

        $parts = [];
        foreach ($params as $name => $value) {
            if ($value instanceof TelegramFile) {
                $parts[] = ['name' => $name, 'contents' => $value->stream, 'filename' => $value->name, 'headers' => ['Content-Type' => $value->mime]];
            } elseif (is_scalar($value)) {
                $parts[] = ['name' => $name, 'contents' => (string) $value];
            }
        }

        return new MultipartStream($parts);
    }

    /** Belt-and-braces: no token fragment survives into an exception message. */
    private function scrubToken(string $message, #[SensitiveParameter] string $botToken): string
    {
        return $botToken === '' ? $message : str_replace($botToken, '[token]', $message);
    }
}
