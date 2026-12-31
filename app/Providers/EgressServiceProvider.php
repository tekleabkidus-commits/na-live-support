<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\Egress\EgressGuard;
use App\Support\Realtime\NamedConnectionBroadcaster;
use Aws\Handler\Guzzle\GuzzleHandler;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

/**
 * Puts EgressGuard into the clients the framework builds for us (ADR 0030). The clients we
 * build ourselves — Telegram, the media fetcher, search — ask the guard at their own door.
 * In `proxy` mode (Docker) nothing here changes anything.
 */
final class EgressServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(EgressGuard::class);

        // Laravel's Http client: the scanner, the breached-password check, the closing of
        // live connections, and (when they are on) AI, SMS and webhooks.
        $this->app->extend(HttpFactory::class, function (HttpFactory $http, Application $app): HttpFactory {
            $guard = $app->make(EgressGuard::class);

            return $guard->enforced() ? $http->globalMiddleware($guard->middleware('', 'live', 'embeddings')) : $http;
        });

        $this->callAfterResolving(BroadcastManager::class, function (BroadcastManager $broadcast): void {
            $guard = $this->app->make(EgressGuard::class);

            $broadcast->extend('reverb', function (Application $app, array $config) use ($broadcast, $guard): NamedConnectionBroadcaster {
                if ($guard->enforced()) {
                    $options = is_array($config['client_options'] ?? null) ? $config['client_options'] : [];
                    $config['client_options'] = ['handler' => $guard->stack('live')] + $options;
                }

                // Every private connection carries its user's name, or no connection can be closed (Doc 07 SEC-01).
                return new NamedConnectionBroadcaster($broadcast->pusher($config));
            });
        });

        $this->callAfterResolving('filesystem', function (FilesystemManager $files): void {
            $guard = $this->app->make(EgressGuard::class);

            if ($guard->enforced()) {
                $files->extend('s3', fn (Application $app, array $config) => $files->createS3Driver(
                    ['http_handler' => new GuzzleHandler($guard->client([], 'storage'))] + $config,
                ));
            }
        });
    }

    public function boot(EgressGuard $guard): void
    {
        if (! $guard->enforced()) {
            return;
        }

        Event::listen(static function (MessageSending $event) use ($guard): void {
            $mailer = config('mail.default');
            // `array` and `log` send nothing anywhere.
            if (in_array($mailer, ['array', 'log'], true)) {
                return;
            }
            $host = config('mail.mailers.smtp.host');
            if ($mailer !== 'smtp' || config('mail.mailers.smtp.url') !== null || ! is_string($host) || ! $guard->allowsSmtp($host)) {
                throw new RuntimeException('outgoing mail refused: the mail server is not on the list of allowed addresses (ADR 0030)');
            }
        });
    }
}
