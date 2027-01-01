<?php

declare(strict_types=1);

namespace App\Domain\Automation\Webhooks;

use App\Http\Middleware\VerifyWebhookSecret;

/**
 * Doc 12 SEC-02 "signed payloads (Doc 01)" — the platform's outbound
 * signature is the MIRROR of its inbound body_hmac contract (Doc 02 FR-24,
 * VerifyWebhookSecret): X-Webhook-Signature = hex HMAC-SHA256 over
 * "{timestamp}.{nonce}.{raw body}" with the destination's secret (ADR 0091),
 * plus X-Webhook-Timestamp and X-Webhook-Nonce. While an old secret still
 * counts, X-Webhook-Signature-Previous is the same sum made with the old one:
 * a receiver compares both with the secret it holds. Timestamp and nonce are INSIDE the
 * signature for the same reason the inbound side insists on it: a body-only
 * HMAC is replayable forever. Pure; the header names are the middleware's own
 * constants so the two sides cannot drift apart silently.
 */
final class WebhookSigner
{
    public const PREVIOUS_SIGNATURE_HEADER = 'X-Webhook-Signature-Previous';

    /**
     * @param  non-empty-list<string>  $secrets  the current secret, then the one before it while it counts
     * @return array<string, string>
     */
    public static function headers(array $secrets, string $body, int $timestamp, string $nonce): array
    {
        return [
            VerifyWebhookSecret::SIGNATURE_HEADER => self::signature($secrets[0], $body, $timestamp, $nonce),
            VerifyWebhookSecret::TIMESTAMP_HEADER => (string) $timestamp,
            VerifyWebhookSecret::NONCE_HEADER => $nonce,
        ] + (isset($secrets[1]) ? [self::PREVIOUS_SIGNATURE_HEADER => self::signature($secrets[1], $body, $timestamp, $nonce)] : []);
    }

    public static function signature(string $secret, string $body, int $timestamp, string $nonce): string
    {
        return hash_hmac('sha256', $timestamp.'.'.$nonce.'.'.$body, $secret);
    }
}
