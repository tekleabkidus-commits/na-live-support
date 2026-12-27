<?php

declare(strict_types=1);

use App\Domain\Conversations\Adapters\Capabilities;
use App\Domain\Conversations\Adapters\DeliverablePayload;
use App\Domain\Conversations\Adapters\DeliveryFailureReason;
use App\Domain\Conversations\Adapters\OutboundMessage;
use App\Domain\Conversations\Adapters\ReplyWindow;
use App\Domain\Conversations\Adapters\SendResult;
use App\Domain\Telegram\Api\TelegramBotApi;
use App\Domain\Telegram\TelegramAdapter;
use Symfony\Component\Process\Process;

/*
|--------------------------------------------------------------------------
| ADR 0025 — "it failed" and "nobody knows" are different answers
|--------------------------------------------------------------------------
|
| Telegram does not recognise a repeated send, so a send may be repeated only when the
| first one certainly never left. The real HTTP client talks to real sockets here: the
| exception a refused connection raises has the SAME class as a lost answer's.
*/

/** @return array{Process, string} the peer and its host:port */
function failingPeer(string $mode): array
{
    $peer = new Process(['php', base_path('tests/Support/Telegram/failing-peer.php'), $mode], timeout: 60);
    $peer->start();
    $peer->waitUntil(static fn (string $type, string $output): bool => str_contains($output, "\n"));

    return [$peer, strtok($peer->getOutput(), "\n")];
}

function lostAnswerSend(string $proxy, string $apiBase = 'http://mock-telegram:8081'): SendResult
{
    config(['telegram.egress_proxy' => 'http://'.$proxy, 'telegram.api_base' => $apiBase, 'telegram.timeout_seconds' => 1, 'telegram.connect_timeout_seconds' => 1]);
    app()->forgetInstance(TelegramBotApi::class);

    return (new TelegramAdapter(
        api: app(TelegramBotApi::class),
        capabilities: new Capabilities(4096, [], true, true, true, true, ReplyWindow::none()),
        botKey: '',
        tokenResolver: static fn (array $channelMeta): string => '8144038611:FAKECREDqqqqqqqqqqqqqqqqqqqqqqqqqqqq',
    ))->send(new OutboundMessage('900000779', DeliverablePayload::text('fixture'), 'fixture-key'));
}

it('the request left and no answer came back: delivery_unknown, never an automatic second send', function (string $mode): void {
    [$peer, $address] = failingPeer($mode);

    try {
        $result = lostAnswerSend($address);

        expect($result->error?->reason)->toBe(DeliveryFailureReason::DeliveryUnknown)
            ->and($result->error?->reason->retryable())->toBeFalse();
        usleep(300_000);
        expect(substr_count($peer->getOutput(), 'arrived'))->toBe(1);
    } finally {
        $peer->stop(1);
    }
})->with(['no answer before the timeout' => 'silent', 'connection closed' => 'close', 'an unreadable 200' => 'garbage']);

it('the request never left: retryable, so an ordinary network fault heals by itself', function (): void {
    expect(lostAnswerSend('127.0.0.1:59999')->error?->reason)->toBe(DeliveryFailureReason::NetworkError); // refused

    // The production shape, https through the proxy: the proxy takes the CONNECT and goes
    // quiet (or drops it), so the message itself was never written.
    foreach (['silent', 'close'] as $mode) {
        [$peer, $address] = failingPeer($mode);
        try {
            expect(lostAnswerSend($address, 'https://api.telegram.org')->error?->reason)->toBe(DeliveryFailureReason::NetworkError, $mode)
                ->and($peer->getOutput())->toContain('arrived CONNECT')->not->toContain('POST');
        } finally {
            $peer->stop(1);
        }
    }
});

it('cURL does not repeat a send behind our back when a kept-open connection dies', function (): void {
    [$peer, $address] = failingPeer('second');

    try {
        lostAnswerSend($address);
        // One client for both sends, as in a worker: its second send finds a kept-open connection.
        $api = app(TelegramBotApi::class);
        $second = null;
        try {
            $api->call('8144038611:FAKECREDqqqqqqqqqqqqqqqqqqqqqqqqqqqq', 'sendMessage', ['chat_id' => 1, 'text' => 'once']);
        } catch (App\Domain\Telegram\Api\TelegramTransportError $second) {
        }
        usleep(300_000);

        expect(substr_count($peer->getOutput(), 'arrived'))->toBe(2, 'one of the two sends went out twice')
            ->and($second?->mayHaveArrived)->toBeTrue();
    } finally {
        $peer->stop(1);
    }
});
