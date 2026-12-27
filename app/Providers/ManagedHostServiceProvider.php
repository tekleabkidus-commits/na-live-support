<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\Logging\SecurityLogTap;
use Illuminate\Support\ServiceProvider;

/**
 * Corrects what a managed host writes into our configuration at start-up (ADR 0026).
 *
 * Laravel Cloud adds its log channels and replaces the attached storage disk AFTER our
 * config files are read (Illuminate\Foundation\Cloud), so the promises made in
 * config/logging.php and config/filesystems.php have to be made again here. Without a
 * managed host none of these keys exist and this class does nothing.
 */
final class ManagedHostServiceProvider extends ServiceProvider
{
    private const LOG_CHANNELS = ['laravel-cloud-socket', 'cloud'];

    public function register(): void
    {
        // SEC-08: no log channel without the scrubber.
        foreach (self::LOG_CHANNELS as $channel) {
            if (is_array(config("logging.channels.{$channel}"))) {
                config(["logging.channels.{$channel}.tap" => [SecurityLogTap::class]]);
            }
        }

        if (! laravel_cloud()) {
            return;
        }

        // Doc 04 T-04: a failed write must be an error, never a silent false.
        config(['filesystems.disks.media.throw' => true]);

        // The browser loads photos and voice from the bucket's own address.
        $host = parse_url(config()->string('filesystems.disks.media.endpoint', ''), PHP_URL_HOST);
        $bucket = config('filesystems.disks.media.bucket');
        if (config('security.csp.media_src') === [] && is_string($host) && is_string($bucket) && $bucket !== '') {
            config(['security.csp.media_src' => ["https://{$bucket}.{$host}"]]);
        }
    }
}
