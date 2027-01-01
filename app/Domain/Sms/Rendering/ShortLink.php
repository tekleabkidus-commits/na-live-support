<?php

declare(strict_types=1);

namespace App\Domain\Sms\Rendering;

use Symfony\Component\Uid\Uuid;

/**
 * The part of a short link behind `/s/` (Doc 14 FR-04 / SEC-05, ADR 0086): `<kind>.<language>.<id>.<signature>`.
 *
 * It holds everything the page needs, so there is no table that somebody could point elsewhere. The id is a UUID in
 * 22 characters instead of 36, because every character of an SMS is paid for. The signature is 48 bits of an HMAC
 * with the application key: the page answers only for addresses this platform wrote. A replaced key stays valid
 * while it is listed in APP_PREVIOUS_KEYS.
 */
final class ShortLink
{
    /** `a` = article, `t` = the same page from a test-send, which is not counted. */
    private const ARTICLE = 'a';

    private const ARTICLE_TEST = 't';

    private const PURPOSE = 'customer-short-link|';

    public static function write(LinkTarget $target): ?string
    {
        if ($target->kind !== 'kb_article' || ! Uuid::isValid($target->id) || preg_match('/^[a-z]{2,8}$/', $target->language) !== 1) {
            return null;
        }
        $payload = implode('.', [
            $target->test ? self::ARTICLE_TEST : self::ARTICLE,
            $target->language,
            self::encode(Uuid::fromString($target->id)->toBinary()),
        ]);

        return $payload.'.'.self::sign($payload, self::keys()[0]);
    }

    /** Null for everything this platform did not write itself. */
    public static function read(string $reference): ?LinkTarget
    {
        if (preg_match('/^([at]\.([a-z]{2,8})\.([A-Za-z0-9_-]{22}))\.([A-Za-z0-9_-]{8})$/D', $reference, $m) !== 1) {
            return null;
        }
        $known = false;
        foreach (self::keys() as $key) {
            $known = hash_equals(self::sign($m[1], $key), $m[4]) || $known;
        }
        $id = $known ? base64_decode(strtr($m[3], '-_', '+/'), true) : false;
        if (! is_string($id) || strlen($id) !== 16) {
            return null;
        }

        return new LinkTarget('kb_article', Uuid::fromBinary($id)->toRfc4122(), $m[2], $reference[0] === self::ARTICLE_TEST);
    }

    private static function sign(string $payload, string $key): string
    {
        return self::encode(substr(hash_hmac('sha256', self::PURPOSE.$payload, $key, true), 0, 6));
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** @return non-empty-list<string> the key in use first */
    private static function keys(): array
    {
        $previous = config('app.previous_keys');
        $keys = array_values(array_filter([config('app.key'), ...(is_array($previous) ? $previous : [])], static fn (mixed $k): bool => is_string($k) && $k !== ''));
        if ($keys === [] || ! is_string(config('app.key')) || config('app.key') === '') {
            throw new \RuntimeException('app.key is required to sign short links');
        }
        /** @var non-empty-list<string> $keys */

        return $keys;
    }
}
