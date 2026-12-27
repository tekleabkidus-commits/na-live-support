<?php

declare(strict_types=1);

use App\Events\Webchat\WidgetConfigPush;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| ADR 0024 — event → `broadcasts` queue → worker → the REAL Reverb → a socket
|--------------------------------------------------------------------------
|
| A browser stand-in subscribes over WSS to the running `reverb` service; the push
| then travels the production road: queued on redis-durable, taken by a queue worker
| reading `broadcasts`, sent over TLS to the internal Reverb address. The two halves
| that were broken — nobody read the queue, and the worker dialled localhost — each
| turn this red on their own.
|
*/

it('a push reaches a subscribed browser through the broadcasts queue', function (): void {
    config(['queue.default' => 'redis', 'broadcasting.default' => 'reverb']);

    $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
    $socket = @stream_socket_client('ssl://reverb:8080', $errno, $errstr, 5, STREAM_CLIENT_CONNECT, $context);
    expect($socket)->not->toBeFalse("could not open a websocket to Reverb: {$errstr}");
    stream_set_timeout($socket, 3);

    fwrite($socket, 'GET /app/'.config('reverb.apps.apps.0.key')."?protocol=7&client=pest&version=1.0 HTTP/1.1\r\n"
        ."Host: reverb:8080\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
        .'Sec-WebSocket-Key: '.base64_encode(random_bytes(16))."\r\nSec-WebSocket-Version: 13\r\n\r\n");
    expect(str_contains((string) fread($socket, 2048), 'connection_established'))->toBeTrue('Reverb never confirmed the connection');

    $widgetId = (string) Str::uuid7();
    $versionId = (string) Str::uuid7();
    $subscribe = (string) json_encode(['event' => 'pusher:subscribe', 'data' => ['channel' => WidgetConfigPush::channelFor($widgetId)]]);
    // One masked text frame (RFC 6455 §5.2); the payload is under 64 KiB.
    $mask = random_bytes(4);
    $masked = $subscribe ^ str_repeat($mask, intdiv(strlen($subscribe), 4) + 1);
    fwrite($socket, "\x81".(strlen($subscribe) < 126 ? chr(0x80 | strlen($subscribe)) : chr(0x80 | 126).pack('n', strlen($subscribe))).$mask.$masked);
    expect(str_contains((string) fread($socket, 2048), 'subscription_succeeded'))->toBeTrue('Reverb never confirmed the subscription');

    commitFixtures(); // queue dispatch is afterCommit (C-06); nothing was written here
    WidgetConfigPush::dispatch($widgetId, 7, $versionId);
    expect(Queue::connection('redis')->size('broadcasts'))->toBe(1);

    Artisan::call('queue:work', ['connection' => 'redis', '--queue' => 'broadcasts', '--stop-when-empty' => true, '--tries' => 1]);

    $frame = (string) fread($socket, 4096);
    fclose($socket);
    expect($frame)->toContain('widget.config.published')->toContain($versionId);
})->group('reverb');
