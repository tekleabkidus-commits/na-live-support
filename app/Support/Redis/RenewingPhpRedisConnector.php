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
     * A web request waits this long at most for one answer. Octane ends a request after 30 seconds
     * (config/octane.php, max_execution_time), but not while it waits in a read; two waits fit into that
     * time. Queue workers, the relay and the scheduler keep the connection's own limit.
     */
    public const WEB_READ_SECONDS = 14.0;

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

        // Here and not in config/database.php: `config:cache` is run by a console program, and what it
        // writes is read by the web process too.
        if (! app()->runningInConsole()) {
            $usual = $config['read_timeout'] ?? null;
            $config['read_timeout'] = is_numeric($usual) && $usual > 0 ? min((float) $usual, self::WEB_READ_SECONDS) : self::WEB_READ_SECONDS;
        }

        $connector = fn () => $this->createClient(array_merge($config, $options, $formattedOptions));

        return new RenewingPhpRedisConnection($connector(), $connector, $config);
    }
}
