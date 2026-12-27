<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\Logging\SecurityLogTap;
use Illuminate\Support\Env;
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

        $this->logWhereThisProcessIsToldTo();

        // Doc 04 T-04: a failed write must be an error, never a silent false.
        config(['filesystems.disks.media.throw' => true]);

        // Without WebSockets there is no key, and the client refuses to be built with none while
        // the app starts (routes/channels.php). Off, and `ops:doctor` says what to attach.
        if (config('broadcasting.default') === 'reverb' && ! is_string(config('broadcasting.connections.reverb.key'))) {
            config(['broadcasting.default' => 'null']);
        }

        // The browser loads photos and voice from the bucket's own address.
        // Without a bucket the endpoint exists and is null: the app must start all the same,
        // or `ops:doctor` cannot say that the bucket is missing.
        $endpoint = config('filesystems.disks.media.endpoint');
        $host = is_string($endpoint) ? parse_url($endpoint, PHP_URL_HOST) : null;
        $bucket = config('filesystems.disks.media.bucket');
        if (config('security.csp.media_src') === [] && is_string($host) && is_string($bucket) && $bucket !== '') {
            config(['security.csp.media_src' => ["https://{$bucket}.{$host}"]]);
        }
    }

    /**
     * The build runs with LOG_STACK=stderr, and `php artisan optimize` saves what it sees, so
     * the running app would keep the build's answer for ever. The variables of the process
     * itself win here: stderr during the build, the owner's setting afterwards. `Env` and not
     * config(), because the saved configuration is exactly what is wrong.
     */
    private function logWhereThisProcessIsToldTo(): void
    {
        $default = Env::get('LOG_CHANNEL');
        if (is_string($default) && $default !== '') {
            config(['logging.default' => $default]);
        }

        $stack = Env::get('LOG_STACK');
        if (is_string($stack) && $stack !== '') {
            config(['logging.channels.stack.channels' => explode(',', $stack)]);
        }
    }
}
