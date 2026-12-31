<?php

declare(strict_types=1);

namespace App\Domain\Reports\Dashboards;

use Illuminate\Support\Str;

/**
 * SEC-04: the secret in a wall screen's address. It carries 256 random bits, the company it was made in, and a signature
 * over both.
 *
 * WHY THE COMPANY IS INSIDE. The screen has nobody signed in, and its row stands behind the company's own row security: the
 * company has to be known before the row can be read. The signature only says WHERE to look (the idea of TenantHint) and
 * cannot be made without the application's key; what the screen may show is decided by the row, found by the hash of the
 * whole token, and by its maker's rights at that moment. The token itself is stored nowhere.
 */
final class TvToken
{
    private const SECRET_BYTES = 32;

    private const SIGNATURE_BYTES = 16;

    public static function mint(string $tenantId): string
    {
        $body = (string) hex2bin(str_replace('-', '', $tenantId)).random_bytes(self::SECRET_BYTES);

        return rtrim(strtr(base64_encode($body.self::sign($body)), '+/', '-_'), '=');
    }

    /** The company it was made in, or null when this application did not write it. */
    public static function tenant(string $token): ?string
    {
        if (preg_match('/^[A-Za-z0-9_-]{86}$/', $token) !== 1) {
            return null;
        }
        $raw = base64_decode(strtr($token, '-_', '+/'), true);
        if ($raw === false || strlen($raw) !== 16 + self::SECRET_BYTES + self::SIGNATURE_BYTES) {
            return null;
        }
        $body = substr($raw, 0, -self::SIGNATURE_BYTES);
        if (! hash_equals(self::sign($body), substr($raw, -self::SIGNATURE_BYTES))) {
            return null;
        }
        $tenant = implode('-', array_map(static fn (array $part): string => substr(bin2hex($body), $part[0], $part[1]), [[0, 8], [8, 4], [12, 4], [16, 4], [20, 12]]));

        return Str::isUuid($tenant) ? $tenant : null;
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    private static function sign(string $body): string
    {
        $key = config('app.key');

        return substr(hash_hmac('sha256', 'report-tv|'.$body, is_string($key) ? $key : '', true), 0, self::SIGNATURE_BYTES);
    }
}
