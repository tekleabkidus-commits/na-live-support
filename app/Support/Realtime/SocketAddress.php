<?php

declare(strict_types=1);

namespace App\Support\Realtime;

/** Where a staff page finds the WebSocket server. Told to the page when it runs, never built into the bundle (Doc 07 FR-04). */
final class SocketAddress
{
    /** @return array{key: string, host: string, port: int, scheme: string}|null null = no WebSocket server: the page asks regularly instead */
    public static function forBrowser(): ?array
    {
        $key = config('reverb.apps.apps.0.key');
        $host = config('reverb.apps.apps.0.options.host');
        $port = config('reverb.apps.apps.0.options.port');
        if (config('broadcasting.default') !== 'reverb' || ! is_string($key) || $key === '' || ! is_string($host) || $host === '') {
            return null;
        }

        return [
            'key' => $key,
            'host' => $host,
            'port' => is_numeric($port) ? (int) $port : 443,
            'scheme' => config('reverb.apps.apps.0.options.scheme') === 'http' ? 'http' : 'https',
        ];
    }
}
