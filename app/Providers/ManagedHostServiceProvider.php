<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\Logging\SecurityLogTap;
use Dotenv\Dotenv;
use Dotenv\Exception\InvalidFileException;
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

        $this->logWhereTheOwnerSays();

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
     * The build runs with LOG_STACK=stderr in its process, and `php artisan optimize` saves that
     * answer. The running processes have no such variable: the owner's settings are in the .env
     * file, which Laravel does not open once the configuration is saved. So it is opened here,
     * for the log settings only; every other setting is right in the saved configuration.
     */
    private function logWhereTheOwnerSays(): void
    {
        $file = $this->app->configurationIsCached() ? $this->environmentFile() : [];
        // The process first: that is where the build is told to use stderr.
        $setting = static function (string $name) use ($file): ?string {
            $value = Env::get($name) ?? $file[$name] ?? null;

            return is_string($value) && $value !== '' ? $value : null;
        };

        if (($default = $setting('LOG_CHANNEL')) !== null) {
            config(['logging.default' => $default]);
        }
        if (($stack = $setting('LOG_STACK')) !== null) {
            config(['logging.channels.stack.channels' => explode(',', $stack)]);
        }
        // The framework looks for LOG_LEVEL in the process only, and otherwise logs everything.
        if (($level = $setting('LOG_LEVEL')) !== null) {
            foreach (self::LOG_CHANNELS as $channel) {
                if (is_array(config("logging.channels.{$channel}"))) {
                    config(["logging.channels.{$channel}.level" => $level]);
                }
            }
        }
    }

    /** @return array<string, string|null> */
    private function environmentFile(): array
    {
        $path = $this->app->environmentFilePath();

        try {
            return is_readable($path) ? Dotenv::parse((string) file_get_contents($path)) : [];
        } catch (InvalidFileException) {
            return []; // its message quotes the file
        }
    }
}
