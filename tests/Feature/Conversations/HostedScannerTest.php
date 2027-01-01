<?php

declare(strict_types=1);

use App\Domain\Conversations\Media\ClamdClient;
use App\Domain\Conversations\Media\HostedScanner;
use App\Domain\Conversations\Media\MediaPipeline;
use App\Domain\Conversations\Media\MediaScanner;
use App\Domain\Conversations\Media\ScanVerdict;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
| ADR 0031 (Doc 04 AC-05/EC-11) — the hosted virus scanner. The answers are the ones
| the vendor's own SDK documents; the live service is tested by `ops:doctor`, never here.
*/

/** @return resource */
function scanBytes(string $bytes)
{
    $stream = fopen('php://temp', 'r+b');
    fwrite($stream, $bytes);
    rewind($stream);

    return $stream;
}

beforeEach(function (): void {
    config(['media.scanner' => 'hosted', 'media.hosted_scanner.key' => 'fixture-scanner-key']);
});

it('is chosen by the setting, and an unknown name stops instead of picking one', function (): void {
    expect(app(MediaScanner::class))->toBeInstanceOf(HostedScanner::class);
    config(['media.scanner' => 'clamd']);
    expect(app(MediaScanner::class))->toBeInstanceOf(ClamdClient::class);
    config(['media.scanner' => 'none']);
    expect(fn () => app(MediaScanner::class))->toThrow(InvalidArgumentException::class, 'MEDIA_SCANNER');
});

it('says clean only for an explicit clean answer', function (): void {
    Http::fake(['*' => Http::response(['status' => 'clean', 'size' => 5, 'realfiletype' => 'x'])]);
    expect(app(MediaScanner::class)->scan(scanBytes('hello')))->toBe(['verdict' => ScanVerdict::Clean, 'signature' => null]);
});

it('says infected with the name of the virus', function (): void {
    Http::fake(['*' => Http::response(['status' => 'infected', 'finding' => 'EICAR-AV-Test'])]);
    expect(app(MediaScanner::class)->scan(scanBytes('x')))->toBe(['verdict' => ScanVerdict::Infected, 'signature' => 'EICAR-AV-Test']);
});

it('holds the file for every other answer', function (mixed $body, int $status): void {
    Http::fake(['*' => Http::response($body, $status)]);
    expect(app(MediaScanner::class)->scan(scanBytes('x'))['verdict'])->toBe(ScanVerdict::Unavailable);
})->with([
    'could not scan it' => [['status' => 'no'], 200],
    'an unknown word' => [['status' => 'CLEAN'], 200],
    'no status' => [['ok' => true], 200],
    'an empty answer' => ['', 200],
    'not JSON' => ['<html>clean</html>', 200],
    'a wrong key' => [['status' => 'clean'], 401],
    'the monthly limit is used up' => [['status' => 'clean'], 429],
    'a broken service' => [['status' => 'clean'], 503],
    'a redirect' => [['status' => 'clean'], 302],
    'accepted for later' => [['status' => 'clean'], 202],
]);

it('holds the file when the service cannot be reached or answers too late', function (): void {
    Http::fake(fn () => throw new Illuminate\Http\Client\ConnectionException('timed out'));
    expect(app(MediaScanner::class)->scan(scanBytes('x'))['verdict'])->toBe(ScanVerdict::Unavailable);
});

it('holds the file, and sends nothing, without a key or above the size limit', function (): void {
    Http::fake();
    expect(app(MediaScanner::class)->scan(scanBytes(str_repeat('a', 10 * 1024 * 1024 + 1)))['verdict'])->toBe(ScanVerdict::Unavailable);
    config(['media.hosted_scanner.key' => '']);
    expect(app(MediaScanner::class)->scan(scanBytes('x'))['verdict'])->toBe(ScanVerdict::Unavailable);
    Http::assertNothingSent();
});

it('tells "I cannot scan this file" from "I cannot scan now"', function (array $body, int $status, bool $ofThisFile): void {
    Http::fake(['*' => Http::response($body, $status)]);
    $answer = app(MediaScanner::class)->scan(scanBytes('x'));
    expect($answer['verdict'])->toBe(ScanVerdict::Unavailable)->and($answer['of_this_file'] ?? false)->toBe($ofThisFile);
})->with([
    'a locked archive' => [['status' => 'no'], 200, true],
    'the monthly limit' => [['status' => 'no'], 429, false],
    'the service is down' => [[], 503, false],
    'an unknown word' => [['status' => 'maybe'], 200, false],
]);

it('sends the bytes to the EU address and nothing about the customer', function (): void {
    Http::fake(['*' => Http::response(['status' => 'clean'])]);
    app(MediaScanner::class)->scan(scanBytes('payment-screenshot'));

    Http::assertSent(function (Request $request): bool {
        $names = array_map(strtolower(...), array_keys($request->headers()));
        sort($names);

        return $request->url() === 'https://eu.developer.attachmentav.com/v1/scan/sync/binary'
            && $request->method() === 'POST'
            && $request->body() === 'payment-screenshot'
            && $request->hasHeader('x-api-key', 'fixture-scanner-key')
            && $names === ['accept', 'content-length', 'content-type', 'host', 'user-agent', 'x-api-key'];
    });
});

it('leaves the file readable for the next step', function (): void {
    Http::fake(['*' => Http::response(['status' => 'clean'])]);
    app(MediaScanner::class)->scan($stream = scanBytes('abc'));

    expect(is_resource($stream) && rewind($stream) ? stream_get_contents($stream) : null)->toBe('abc');
});

it('never writes the key or the file to the log', function (): void {
    $log = Illuminate\Support\Facades\Log::spy();
    Http::fake(['*' => Http::response(['status' => 'no'], 500)]);
    app(MediaScanner::class)->scan(scanBytes('payment-screenshot'));

    $log->shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $context === ['metric' => 'media.scan_unavailable', 'reason' => 'http_500']);
});

it('refuses a file the scanner cannot take, instead of holding it for ever', function (): void {
    createTenant();
    $cap = new ReflectionMethod(MediaPipeline::class, 'capBytes');
    expect($cap->invoke(app(MediaPipeline::class)))->toBe(10 * 1024 * 1024);
    config(['media.scanner' => 'clamd']);
    expect($cap->invoke(app(MediaPipeline::class)))->toBe(25 * 1024 * 1024); // the registered default, unchanged in Docker
});
