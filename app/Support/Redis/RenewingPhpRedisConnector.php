<?php

declare(strict_types=1);

namespace App\Support\Redis;

use Illuminate\Redis\Connectors\PhpRedisConnector;
use Illuminate\Support\Arr;

/**
 * Builds every (single-server) Redis connection of the application as a
 * RenewingPhpRedisConnection (ADR 0043). Registered once, in AppServiceProvider, under the
 * driver name `phpredis`, so that the cache, the queues, Horizon, the locks and the
 * application's own lists all get it without naming it.
 */
final class RenewingPhpRedisConnector extends PhpRedisConnector
{
    /**
     * The body is PhpRedisConnector::connect() with the connection class changed.
     *
     * @param  array<string, mixed>  $config
     * @param  array<string, mixed>  $options
     */
    public function connect(array $config, array $options): RenewingPhpRedisConnection
    {
        $formattedOptions = Arr::pull($config, 'options', []);
        $formattedOptions = is_array($formattedOptions) ? $formattedOptions : [];

        if (isset($config['prefix'])) {
            $formattedOptions['prefix'] = $config['prefix'];
        }

        $connector = fn () => $this->createClient(array_merge($config, $options, $formattedOptions));

        return new RenewingPhpRedisConnection($connector(), $connector, $config);
    }
}
