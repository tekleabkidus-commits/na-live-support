<?php

declare(strict_types=1);

use App\Domain\Conversations\Media\HostedScanner;
use App\Domain\Conversations\Media\MediaScanner;
use App\Support\Logging\SecurityLogTap;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Process\Process;
use Tests\Support\ManagedHost;

/*
| ADR 0026/0028/0029 — the application as Laravel Cloud starts it. The framework itself
| rewrites part of our configuration there; these tests prove what is left afterwards.
*/

/** @param  array<string, string|null>  $extra */
function startOnManagedHost(array $extra = []): void
{
    $test = test();
    ManagedHost::boot(fn () => (fn () => $this->refreshApplication())->call($test->target ?? $test), $extra);
}

it('keeps the log scrubber on the channels the platform adds', function (): void {
    startOnManagedHost();

    foreach (['laravel-cloud-socket', 'cloud'] as $channel) {
        expect(config("logging.channels.{$channel}.handler"))->not->toBeNull()
            ->and(config("logging.channels.{$channel}.tap"))->toBe([SecurityLogTap::class]);
    }
});

it('keeps storage errors loud, private links signed for the bucket, and photos visible', function (): void {
    startOnManagedHost();

    expect(config('filesystems.disks.media.throw'))->toBeTrue()
        ->and(config('security.csp.media_src'))->toBe(['https://fixture-bucket.fixtureaccount.eu.r2.cloudflarestorage.com']);

    // The policy names exactly the address a signed link uses.
    $link = Illuminate\Support\Facades\Storage::disk('media')->temporaryUrl('t/1/x.jpg', Carbon\CarbonImmutable::now()->addMinutes(5));
    expect('https://'.parse_url($link, PHP_URL_HOST))->toBe(config('security.csp.media_src')[0]);
});

it('uses the managed WebSockets address for the browser and the server, and checks its certificate', function (): void {
    startOnManagedHost();

    expect(config('broadcasting.connections.reverb.options.host'))->toBe('ws-fixture-reverb.laravel.cloud')
        ->and(config('broadcasting.connections.reverb.options.port'))->toBe('443')
        ->and(config('services.reverb.internal_host'))->toBe('ws-fixture-reverb.laravel.cloud')
        ->and(config('services.reverb.verify_tls'))->toBeTrue()
        ->and(config('security.csp.connect_src'))->toBe(['wss://ws-fixture-reverb.laravel.cloud']);
});

it('leaves the Docker addresses as they were', function (): void {
    expect(config('services.reverb.internal_host'))->toBe('reverb')
        ->and(config('services.reverb.verify_tls'))->toBeFalse()
        ->and(config('trustedproxy.proxies'))->toBe([])
        ->and(config('media.scanner'))->toBe('clamd');
});

it('picks the hosted scanner, the in-app allowlist and the edge address by itself', function (): void {
    startOnManagedHost();

    expect(app(MediaScanner::class))->toBeInstanceOf(HostedScanner::class)
        ->and(config('egress.mode'))->toBe('app')
        ->and(config('egress.off'))->toBe(['ai', 'sms'])
        ->and(config('ai.providers.local-embeddings.base_url'))->toBe('') // no such service there (ADR 0087)
        ->and(config('trustedproxy.proxies'))->toBe('*')
        ->and(config('trustedproxy.edge_client_address'))->toBeTrue();
});

it('does not serve tenants with the owner login the platform injects', function (): void {
    startOnManagedHost(['DB_USERNAME' => 'cloud_owner', 'DB_PASSWORD' => 'x', 'DB_APP_USERNAME' => 'app', 'DB_APP_PASSWORD' => 'app_local_password']);

    expect(config('database.connections.pgsql.username'))->toBe('app')
        ->and(config('database.connections.pgsql_owner.username'))->toBe('cloud_owner');
});

it('speaks TLS to both caches when the platform asks for it', function (): void {
    startOnManagedHost(['REDIS_VOLATILE_SCHEME' => 'tls', 'REDIS_DURABLE_SCHEME' => 'tls']);

    foreach (['default', 'volatile', 'durable'] as $connection) {
        expect(config("database.redis.{$connection}.scheme"))->toBe('tls');
    }
});

it('starts with nothing attached yet, so that ops:doctor can name what is missing', function (): void {
    $test = test();
    ManagedHost::boot(function () use ($test): void {
        (fn () => $this->refreshApplication())->call($test->target ?? $test);
        Artisan::call('ops:doctor');
    }, [
        'APP_ENV' => 'production', 'BROADCAST_CONNECTION' => 'reverb', 'MAIL_MAILER' => 'smtp', 'MEDIA_DISK' => 'media',
        'LARAVEL_CLOUD_DISK_CONFIG' => null, 'AWS_BUCKET' => null, 'AWS_ACCESS_KEY_ID' => null, 'AWS_SECRET_ACCESS_KEY' => null,
        'REVERB_HOST' => null, 'REVERB_PORT' => null, 'REVERB_APP_ID' => null, 'REVERB_APP_KEY' => null, 'REVERB_APP_SECRET' => null,
        'MEILISEARCH_HOST' => null, 'MEILISEARCH_KEY' => null, 'MEDIA_SCANNER_KEY' => null, 'MAIL_HOST' => null,
        'REDIS_VOLATILE_HOST' => null, 'REDIS_DURABLE_HOST' => null, 'REDIS_VOLATILE_PORT' => null, 'REDIS_DURABLE_PORT' => null,
    ]);

    expect(config('filesystems.disks.media.endpoint'))->toBeNull()
        ->and(config('security.csp.media_src'))->toBe([])
        ->and(Artisan::output())->toContain('OK       database logins: ')
        ->toMatch('/^PROBLEM +fast cache: .*REDIS_VOLATILE_/m')
        ->toMatch('/^PROBLEM +queue cache: .*REDIS_DURABLE_/m')
        ->toMatch('/^PROBLEM +live updates \(WebSockets\): .*Attach WebSockets/m')
        ->toMatch('/^PROBLEM +search: .*MEILISEARCH_HOST/m')
        ->toMatch('/^PROBLEM +file storage: .*bucket with the disk name "media"/m')
        ->toMatch('/^PROBLEM +virus scanner: MEDIA_SCANNER_KEY is empty/m')
        ->toMatch('/^PROBLEM +email: .*MAIL_/m');
});

/*
| The real case, as measured on Laravel Cloud: the build runs with LOG_STACK=stderr in its process
| and saves the configuration; the running processes have a .env file with the owner's settings,
| and none of them in their environment. Separate processes in a copy of the project folder, so
| that the saved configuration and the .env file are real files and nothing leaks from this one.
*/
it('logs to the platform in every process, although the build saved another channel, and still removes secrets', function (): void {
    $project = sys_get_temp_dir().'/fixture-'.bin2hex(random_bytes(6));
    foreach (['bootstrap/cache', 'storage/framework/views', 'storage/framework/cache', 'storage/logs'] as $directory) {
        mkdir("{$project}/{$directory}", 0700, true);
    }
    foreach (['app', 'config', 'database', 'lang', 'public', 'registries', 'resources', 'routes', 'vendor', 'composer.json'] as $name) {
        symlink(base_path($name), "{$project}/{$name}");
    }
    foreach (['artisan', 'bootstrap/app.php', 'bootstrap/providers.php'] as $file) {
        copy(base_path($file), "{$project}/{$file}"); // not links: they find the project by their own place
    }
    file_put_contents("{$project}/.env", "LOG_CHANNEL=stack\nLOG_STACK=laravel-cloud-socket\nLOG_LEVEL=info\n");
    file_put_contents("{$project}/run.php", <<<'PHP'
        <?php
        require __DIR__.'/vendor/autoload.php';
        $app = require __DIR__.'/bootstrap/app.php';
        $app->make($argv[1])->bootstrap();
        Illuminate\Support\Facades\Log::debug('fixture debug line');
        Illuminate\Support\Facades\Log::warning('fixture line', ['password' => 'fixture-secret-password']);
        echo json_encode([
            'saved' => $app->configurationIsCached(),
            'variable' => Illuminate\Support\Env::get('LOG_STACK'),
            'stack' => config('logging.channels.stack.channels'),
        ]);
        PHP);

    $socket = stream_socket_server("unix://{$project}/log.sock");
    // `false` removes a variable from the process.
    $run = static function (array $command, string|false $stack) use ($project): Process {
        $process = new Process([PHP_BINARY, ...$command], $project, [
            'LARAVEL_CLOUD' => '1', 'LARAVEL_CLOUD_LOG_SOCKET' => "unix://{$project}/log.sock",
            'LOG_STACK' => $stack, 'LOG_CHANNEL' => false, 'LOG_LEVEL' => false, 'EGRESS_MODE' => false,
        ]);
        $process->mustRun();

        return $process;
    };

    try {
        $run(['artisan', 'optimize'], 'stderr');
        expect((require "{$project}/bootstrap/cache/config.php")['logging']['channels']['stack']['channels'])->toBe(['stderr']);

        // A later build command: configuration saved, and still told to use stderr.
        $build = $run(['run.php', ConsoleKernel::class], 'stderr');
        expect(json_decode($build->getOutput(), true)['stack'])->toBe(['stderr'])
            ->and($build->getErrorOutput())->toContain('fixture line')->not->toContain('fixture-secret-password');

        // Horizon, the relay, the lanes, the scheduler and the console start one kernel, Octane the other.
        foreach ([ConsoleKernel::class, HttpKernel::class] as $kernel) {
            $app = $run(['run.php', $kernel], false);
            expect(json_decode($app->getOutput(), true))->toBe(['saved' => true, 'variable' => null, 'stack' => ['laravel-cloud-socket']])
                ->and($app->getErrorOutput())->not->toContain('fixture');

            $lines = (string) stream_get_contents(stream_socket_accept($socket, 2));
            expect($lines)->toContain('fixture line')->toContain('[scrubbed]')
                ->not->toContain('fixture-secret-password')
                ->not->toContain('fixture debug line'); // LOG_LEVEL=info counts there too
        }
    } finally {
        fclose($socket);
        (new Filesystem)->deleteDirectory($project);
    }
});
