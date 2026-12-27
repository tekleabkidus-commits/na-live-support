<?php

declare(strict_types=1);

use App\Domain\Conversations\Media\HostedScanner;
use App\Domain\Conversations\Media\MediaScanner;
use App\Support\Logging\SecurityLogTap;
use Tests\Support\ManagedHost;

/*
| ADR 0026/0028/0029 — the application as Laravel Cloud starts it. The framework itself
| rewrites part of our configuration there; these tests prove what is left afterwards.
*/

/** @param  array<string, string>  $extra */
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
