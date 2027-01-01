<?php

declare(strict_types=1);

namespace App\Domain\Branding\Checks;

/** Doc 16 SEC-02 (B7-S15): where a link of the footer may lead. Whole addresses, encrypted, with a host that is what it looks like. */
final class LinkRule
{
    /** @return 'empty'|'script'|'http'|'address'|null what is wrong with it */
    public static function problem(string $url): ?string
    {
        if (trim($url) === '') {
            return 'empty';
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (in_array($scheme, ['javascript', 'data', 'vbscript', 'file', 'blob'], true) || preg_match('/^\s*(javascript|data|vbscript)\s*:/i', $url) === 1) {
            return 'script';
        }
        if ($scheme === 'http') {
            return 'http';
        }
        $host = (string) parse_url($url, PHP_URL_HOST);
        // "https://bank.example@other.example" shows one name and leads to another.
        $honest = $scheme === 'https' && filter_var($url, FILTER_VALIDATE_URL) !== false && parse_url($url, PHP_URL_USER) === null
            && preg_match('/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+([a-z]{2,63}|xn--[a-z0-9-]{2,59})$/i', $host) === 1;

        return $honest ? null : 'address';
    }
}
