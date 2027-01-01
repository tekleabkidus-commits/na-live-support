<?php

declare(strict_types=1);

use App\Domain\Conversations\Media\MediaFetcher;
use App\Domain\Telegram\Api\TelegramApi;
use App\Domain\Telegram\Api\TelegramTransportError;
use App\Support\Egress\EgressGuard;
use App\Support\Egress\EgressRefused;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ManagedHost;

/*
| ADR 0030 (Doc 04 SEC-03) — the allowlist inside the app, for a host without our proxy.
| Nothing here dials out: a refusal happens before a connection, and the "allowed" cases
| end in a mock handler placed BEHIND the guard.
*/

function managedHost(array $extra = []): void
{
    $test = test();
    ManagedHost::boot(fn () => (fn () => $this->refreshApplication())->call($test->target ?? $test), $extra);
}

function refusal(string $url, array $services = ['']): ?string
{
    config(['egress.mode' => 'app']);

    return app(EgressGuard::class)->refusal(new Uri($url), $services);
}

it('is the same list as the Docker proxy, host by host', function (): void {
    $lines = file(base_path('docker/egress-proxy/filter'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    $proxy = [];
    foreach ($lines as $line) {
        if (! str_starts_with($line, '#')) {
            // Every rule must be one exact, anchored host name.
            expect($line)->toMatch('/^\^[a-z0-9\\\\.-]+\$$/');
            $proxy[] = str_replace('\\', '', trim($line, '^$'));
        }
    }
    $fixturesOfTheDevStack = ['mock-telegram', 'mock-sms', 'mock-ai', 'minio'];

    expect(collect($proxy)->diff($fixturesOfTheDevStack)->sort()->values()->all())
        ->toBe(collect(config()->array('egress.hosts'))->keys()->sort()->values()->all());
});

it('allows Telegram, the scanner and the password check, and nothing else', function (string $url, bool $allowed): void {
    expect(refusal($url) === null)->toBe($allowed);
})->with([
    ['https://api.telegram.org/bot1:x/getMe', true],
    ['https://API.telegram.org/x', true],
    ['https://eu.developer.attachmentav.com/v1/whoami', true],
    ['https://api.pwnedpasswords.com/range/ABCDE', true],
    'AI is off for the pilot' => ['https://api.addisassistant.com/v1', false],
    'SMS is off for the pilot' => ['https://api.geezsms.com/', false],
    'any other host' => ['https://example.com/', false],
    'a look-alike suffix' => ['https://api.telegram.org.evil.example/', false],
    'a look-alike prefix' => ['https://evil-api.telegram.org/', false],
    'a subdomain' => ['https://x.api.telegram.org/', false],
    'a trailing dot' => ['https://api.telegram.org./', false],
    'a login hiding the real host' => ['https://api.telegram.org@evil.example/', false],
    'a login on an allowed host' => ['https://user:pass@api.telegram.org/', false],
    'cleartext' => ['http://api.telegram.org/', false],
    'another port' => ['https://api.telegram.org:8443/', false],
    'the cloud metadata address' => ['https://169.254.169.254/latest/meta-data/', false],
    'this machine' => ['https://127.0.0.1/', false],
    'our own search server, on the public list' => ['https://ms-fixture.fra.meilisearch.io/', false],
]);

it('allows AI again only when it is switched on', function (): void {
    config(['egress.off' => ['sms']]);

    expect(refusal('https://api.addisassistant.com/v1'))->toBeNull()
        ->and(refusal('https://api.geezsms.com/'))->toContain('switched off');
});

it('lets each client reach its own rented service and no other', function (string $service, string $url, bool $allowed): void {
    config([
        'services.meilisearch.host' => 'https://ms-fixture.fra.meilisearch.io',
        'ai.providers.local-embeddings.base_url' => 'https://fixture-embeddings.laravel.cloud/v1',
        'services.reverb.internal_host' => 'ws-fixture-reverb.laravel.cloud',
        'filesystems.disks.media.endpoint' => 'https://acc.eu.r2.cloudflarestorage.com',
        'filesystems.disks.media.bucket' => 'fixture-bucket',
    ]);

    expect(refusal($url, [$service]) === null)->toBe($allowed);
})->with([
    ['search', 'https://ms-fixture.fra.meilisearch.io/health', true],
    ['search', 'https://ms-somebody-else.fra.meilisearch.io/', false],
    ['search', 'https://api.telegram.org/', false],
    ['live', 'https://ws-fixture-reverb.laravel.cloud/apps/1/events', true],
    ['live', 'https://acc.eu.r2.cloudflarestorage.com/', false],
    ['embeddings', 'https://fixture-embeddings.laravel.cloud/v1/embeddings', true],
    ['embeddings', 'http://fixture-embeddings.laravel.cloud/v1/embeddings', false],
    ['embeddings', 'https://somebody-else.laravel.cloud/v1/embeddings', false],
    ['', 'https://fixture-embeddings.laravel.cloud/v1/embeddings', false],
    ['storage', 'https://fixture-bucket.acc.eu.r2.cloudflarestorage.com/t/1', true],
    ['storage', 'https://acc.eu.r2.cloudflarestorage.com/fixture-bucket', true],
    ['storage', 'https://other-bucket.acc.eu.r2.cloudflarestorage.com/', false],
]);

it('refuses a rented service whose setting points outside its provider', function (): void {
    config(['services.meilisearch.host' => 'https://evil.example', 'ai.providers.local-embeddings.base_url' => 'https://evil.example/v1']);

    expect(refusal('https://evil.example/', ['search']))->not->toBeNull()
        ->and(refusal('https://evil.example/v1/embeddings', ['embeddings']))->not->toBeNull();
});

it('checks every redirect, and refuses a client that skips certificate checks', function (): void {
    config(['egress.mode' => 'app']);
    $behind = new MockHandler([new Response(302, ['Location' => 'https://evil.example/steal']), new Response(200)]);
    $stack = HandlerStack::create($behind);
    $stack->push(app(EgressGuard::class)->middleware(''));
    $client = new Client(['handler' => $stack]);

    expect(fn () => $client->get('https://api.telegram.org/a'))->toThrow(EgressRefused::class, 'evil.example');
    expect($behind->count())->toBe(1); // the second answer was never asked for

    expect(fn () => $client->get('https://api.telegram.org/a', ['verify' => false]))->toThrow(EgressRefused::class, 'certificate');
});

it('is strict for every mode except the literal word proxy', function (mixed $mode, bool $enforced): void {
    config(['egress.mode' => $mode]);

    expect(app(EgressGuard::class)->enforced())->toBe($enforced);
})->with([['proxy', false], ['app', true], ['Proxy', true], ['', true], [null, true], ['off', true]]);

it('changes nothing in Docker: the proxy stays the control there', function (): void {
    expect(config('egress.mode'))->toBe('proxy')
        ->and(app(EgressGuard::class)->searchClient())->toBeNull()
        ->and(app(Illuminate\Http\Client\Factory::class)->getGlobalMiddleware())->toBe([]);
});

// ── the real clients of a managed host, as the container builds them ────────────────────

it('guards every client the platform really uses there', function (): void {
    managedHost();
    expect(config('egress.mode'))->toBe('app');

    // Laravel's Http client: password check, scanner, webhooks, SMS, AI.
    Http::fake();
    expect(Http::get('https://api.pwnedpasswords.com/range/ABCDE')->successful())->toBeTrue();
    expect(fn () => Http::get('https://example.com/'))->toThrow(ConnectionException::class, 'refused');
    expect(fn () => Http::withOptions(['proxy' => 'http://egress-proxy:8888'])->get('https://api.geezsms.com/'))->toThrow(ConnectionException::class, 'refused');

    // The media fetcher, which follows addresses that customers influence.
    expect(fn () => app(MediaFetcher::class)->fetch('https://169.254.169.254/latest', 1024))->toThrow(RuntimeException::class, 'refused');

    // Live updates and storage refuse an address that is not theirs.
    expect(Broadcast::connection('reverb'))->toBeInstanceOf(App\Support\Realtime\NamedConnectionBroadcaster::class); // and still name every connection (Doc 07 SEC-01)
    config(['services.reverb.internal_host' => 'other.laravel.cloud']);
    expect(fn () => Broadcast::connection('reverb')->broadcast(['x'], 'e'))->toThrow(Illuminate\Broadcasting\BroadcastException::class, 'refused');
    config(['filesystems.disks.media.endpoint' => 'https://evil.example', 'filesystems.disks.media.bucket' => 'b']);
    Storage::forgetDisk('media');
    expect(fn () => Storage::disk('media')->put('k', 'v'))->toThrow(League\Flysystem\UnableToWriteFile::class, 'refused');
    config(['services.meilisearch.host' => 'https://evil.example']);
    expect(fn () => app(App\Domain\Kb\Search\KbSearchIndex::class)->client()->health())->toThrow(Meilisearch\Exceptions\CommunicationException::class, 'refused');
});

it('tells the Telegram lane that a refused call never left, and never shows the token', function (): void {
    managedHost(['TELEGRAM_API_BASE' => 'https://evil.example']);

    try {
        app(TelegramApi::class)->call('123:fixture-token', 'sendMessage', ['chat_id' => 1]);
        test()->fail('it should have been refused');
    } catch (TelegramTransportError $e) {
        expect($e->getMessage())->toContain('refused')->not->toContain('fixture-token');
        expect((new ReflectionObject($e))->getProperty('mayHaveArrived')->getValue($e))->toBeFalse(); // safe to retry (ADR 0025)
    }
});

it('sends mail only through the listed mail server', function (): void {
    managedHost(['MAIL_HOST' => 'smtp.evil.example']);

    expect(fn () => Mail::raw('x', fn ($m) => $m->to('a@example.test')))->toThrow(RuntimeException::class, 'outgoing mail refused');
});

it('has no outgoing connection that goes around the guard', function (): void {
    // A new raw client must be built with EgressGuard, or be added here with a reason.
    $allowed = [
        'app/Support/Egress/EgressGuard.php' => 'the guard itself',
        'app/Domain/Conversations/Media/ClamdClient.php' => 'clamd on the private Docker network',
        'app/Domain/Inbox/Search/SearchIndex.php' => 'Meilisearch client, given the guarded client',
        'app/Domain/Kb/Search/KbSearchIndex.php' => 'Meilisearch client, given the guarded client',
        'app/Domain/Customers/Search/CustomerSearchIndex.php' => 'Meilisearch client, given the guarded client',
    ];
    $found = [];
    foreach (Illuminate\Support\Facades\File::allFiles(app_path()) as $file) {
        $code = php_strip_whitespace($file->getPathname());
        if (preg_match('/\bnew\s+\\\\?(?:[A-Za-z]+\\\\)*(?:Guzzle)?Client\s*\(|\bcurl_(?:init|exec)\s*\(|\bp?fsockopen\s*\(|\bstream_socket_client\s*\(|\bsocket_connect\s*\(|(?:file_get_contents|fopen|copy|readfile)\s*\(\s*[\'"](?:https?|ftp):|\bnew\s+\\\\?SoapClient/', $code) === 1) {
            $found[] = 'app/'.str_replace('\\', '/', $file->getRelativePathname());
        }
    }
    sort($found);
    $expected = array_keys($allowed);
    sort($expected);

    expect($found)->toBe($expected);
    foreach (['Inbox/Search/SearchIndex', 'Kb/Search/KbSearchIndex', 'Customers/Search/CustomerSearchIndex'] as $index) {
        expect(file_get_contents(app_path("Domain/{$index}.php")))->toContain('EgressGuard::class)->searchClient()');
    }
});

it('ADR 0026: tells "switched off by the owner" from "not on the list" and from "allowed"', function (): void {
    config(['egress.mode' => 'app', 'egress.off' => ['ai', 'sms']]);
    $guard = app(EgressGuard::class);

    expect($guard->switchedOff('https://api.addisassistant.com/v1'))->toBeTrue()
        ->and($guard->switchedOff('https://api.telegram.org/x'))->toBeFalse()
        ->and($guard->switchedOff('https://api.addisassistant.example/v1'))->toBeFalse('a wrong address is a mistake, not a decision')
        ->and($guard->switchedOff(''))->toBeFalse();

    config(['egress.off' => ['sms']]);
    expect($guard->switchedOff('https://api.addisassistant.com/v1'))->toBeFalse();

    // In Docker the proxy decides and EGRESS_OFF is not read (config/egress.php).
    config(['egress.mode' => 'proxy', 'egress.off' => ['ai', 'sms']]);
    expect($guard->switchedOff('https://api.addisassistant.com/v1'))->toBeFalse();
});
