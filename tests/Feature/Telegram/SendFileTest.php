<?php

declare(strict_types=1);

use App\Domain\Conversations\Adapters\Capabilities;
use App\Domain\Conversations\Adapters\DeliverableKind;
use App\Domain\Conversations\Adapters\DeliverablePayload;
use App\Domain\Conversations\Adapters\DeliveryFailureReason;
use App\Domain\Conversations\Adapters\OutboundMedia;
use App\Domain\Conversations\Adapters\OutboundMessage;
use App\Domain\Conversations\Adapters\ReplyWindow;
use App\Domain\Conversations\Adapters\SendState;
use App\Domain\Conversations\Adapters\SupportsEdit;
use App\Domain\Telegram\Api\TelegramApiError;
use App\Domain\Telegram\Api\TelegramBotApi;
use App\Domain\Telegram\Api\TelegramFile;
use App\Domain\Telegram\Api\TelegramTransportError;
use App\Domain\Telegram\TelegramAdapter;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\Adapters\ScriptedTelegramApi;

/*
|--------------------------------------------------------------------------
| Doc 05 FR-16, FR-18, T-07, NFR-06, ADR 0025, ADR 0083 — a file really goes to Telegram
|--------------------------------------------------------------------------
*/

const SEND_FILE_TOKEN = '8144038606:FAKECREDffffffffffffffffffffffffff';

/** @return resource */
function fileBytes(string $bytes)
{
    $stream = fopen('php://temp', 'w+b');
    fwrite($stream, $bytes);
    rewind($stream);

    return $stream;
}

function sendFileAdapter(App\Domain\Telegram\Api\TelegramApi $api, ?Closure $open = null): TelegramAdapter
{
    return new TelegramAdapter(
        api: $api,
        capabilities: new Capabilities(4096, ['photo', 'voice', 'video', 'audio', 'document', 'sticker'], true, true, true, true, ReplyWindow::duration(86_400)),
        botKey: 'file-bot',
        tokenResolver: static fn (): string => SEND_FILE_TOKEN,
        openFile: $open ?? static fn (string $key) => fileBytes('[FIXTURE] bytes of '.$key),
    );
}

function telegramDocument(?string $caption = null, string $name = 'receipt.pdf'): DeliverablePayload
{
    return DeliverablePayload::media(DeliverableKind::Document, new OutboundMedia('t/x/f.pdf', 'application/pdf', 30, fileName: $name), $caption);
}

it('the bytes, the name, the caption and the business line reach the Bot API through the egress proxy', function (): void {
    config(['telegram.egress_proxy' => 'http://egress-proxy:8888', 'telegram.api_base' => 'http://mock-telegram:8081']);
    app()->forgetInstance(TelegramBotApi::class);
    $chat = 'file-chat-'.Str::random(8); // the mock is shared: this test looks only at its own call

    $result = sendFileAdapter(app(TelegramBotApi::class))->send(new OutboundMessage($chat, telegramDocument('Your receipt ✅'), channelMeta: ['business_connection_id' => 'conn-9']));

    $call = collect(Http::get('http://mock-telegram:8081/_recorded')->json('calls'))->first(fn (array $one): bool => str_contains((string) ($one['params']['_raw'] ?? ''), $chat));
    $raw = (string) ($call['params']['_raw'] ?? '');
    expect($result->state)->toBe(SendState::Sent)
        ->and($call['method'])->toBe('sendDocument')
        ->and($raw)->toContain('name="document"; filename="receipt.pdf"')->toContain('Content-Type: application/pdf')->toContain('[FIXTURE] bytes of t/x/f.pdf')
        ->and($raw)->toContain('name="caption"')->toContain('Your receipt ✅')->toContain('name="business_connection_id"')->toContain('conn-9')
        ->and($raw)->not->toContain('http')->not->toContain(SEND_FILE_TOKEN); // T-07: no address of our store goes along
});

it('each kind has its method and its field', function (DeliverableKind $kind, string $method, string $field): void {
    $api = new ScriptedTelegramApi;
    $result = sendFileAdapter($api)->send(new OutboundMessage('c', DeliverablePayload::media($kind, new OutboundMedia('t/x/f', 'x/y', 3))));

    expect($api->calls[0]['method'])->toBe($method)
        ->and($api->calls[0]['params'][$field])->toBeInstanceOf(TelegramFile::class)
        ->and($api->calls[0]['params'])->not->toHaveKey('caption')
        ->and($result->externalMessageId)->toBe('5000');
})->with([
    [DeliverableKind::Photo, 'sendPhoto', 'photo'],
    [DeliverableKind::Document, 'sendDocument', 'document'],
    [DeliverableKind::Video, 'sendVideo', 'video'],
    [DeliverableKind::Audio, 'sendAudio', 'audio'],
    [DeliverableKind::Voice, 'sendVoice', 'voice'],
]);

it('a photo that Telegram takes as a photo is one; too large, too long or another format is a document', function (string $mime, int $mb, ?int $width, ?int $height, DeliverableKind $kind): void {
    expect(sendFileAdapter(new ScriptedTelegramApi)->kindOfFile($mime, $mb * 1024 * 1024, $width, $height))->toBe($kind);
})->with([
    ['image/jpeg', 10, 4000, 3000, DeliverableKind::Photo],
    ['image/jpeg', 11, 4000, 3000, DeliverableKind::Document],
    ['image/png', 1, 6000, 4001, DeliverableKind::Document],
    ['image/png', 1, 4200, 200, DeliverableKind::Document],
    ['image/gif', 1, 100, 100, DeliverableKind::Document],
    ['image/heic', 1, null, null, DeliverableKind::Document],
    ['video/mp4', 20, null, null, DeliverableKind::Video],
    ['video/quicktime', 20, null, null, DeliverableKind::Document],
    ['audio/mpeg', 1, null, null, DeliverableKind::Audio],
    ['application/pdf', 1, null, null, DeliverableKind::Document],
]);

it('a caption holds 1024 letters as Telegram counts them, and a longer one is never sent', function (): void {
    $api = new ScriptedTelegramApi;
    $adapter = sendFileAdapter($api);

    expect($adapter->captionFits(str_repeat('ሀ', 1024)))->toBeTrue()
        ->and($adapter->captionFits(str_repeat('ሀ', 1025)))->toBeFalse()
        ->and($adapter->captionFits(str_repeat('✅', 1024)))->toBeTrue()
        ->and($adapter->captionFits(str_repeat('😀', 513)))->toBeFalse()
        ->and($adapter->send(new OutboundMessage('c', telegramDocument(str_repeat('a', 1025))))->error?->reason)->toBe(DeliveryFailureReason::InvalidContent)
        ->and($api->calls)->toBe([]);
});

it('when our own store does not give the file, Telegram is not asked, and it is tried again', function (): void {
    $api = new ScriptedTelegramApi;
    $result = sendFileAdapter($api, static fn (string $key) => throw new RuntimeException('store down'))->send(new OutboundMessage('c', telegramDocument()));

    expect($result->error?->reason)->toBe(DeliveryFailureReason::FileUnavailable)
        ->and($result->error?->retryable())->toBeTrue()
        ->and($api->calls)->toBe([]);
});

it('a refusal of a file is classified like that of a text', function (int $status, string $description, DeliveryFailureReason $reason): void {
    $api = new ScriptedTelegramApi;
    $api->script(TelegramApiError::fromResponse('sendDocument', $status, ['ok' => false, 'error_code' => $status, 'description' => $description]));

    expect(sendFileAdapter($api)->send(new OutboundMessage('c', telegramDocument()))->error?->reason)->toBe($reason);
})->with([
    [403, 'Forbidden: bot was blocked by the user', DeliveryFailureReason::BlockedByUser],
    [413, 'Request Entity Too Large', DeliveryFailureReason::InvalidContent],
    [400, 'Bad Request: PHOTO_INVALID_DIMENSIONS', DeliveryFailureReason::InvalidContent],
    [502, 'Bad Gateway', DeliveryFailureReason::ChannelUnavailable],
]);

it('ADR 0025: an upload that broke off half-way did not arrive and is tried again; one that was sent whole may have arrived', function (float $sentShare, bool $mayHaveArrived): void {
    $bytes = str_repeat('x', 10_000);
    $handler = new MockHandler([static function (Request $request) use ($sentShare): ConnectException {
        return new ConnectException('cut while talking to /bot'.SEND_FILE_TOKEN.'/', $request, null, [
            'pretransfer_time' => 0.2, 'size_upload' => (int) ((float) $request->getBody()->getSize() * $sentShare),
        ]);
    }]);
    $api = new TelegramBotApi(new Client(['handler' => $handler]), 'http://api.invalid');

    try {
        $api->call(SEND_FILE_TOKEN, 'sendDocument', ['chat_id' => 'c', 'document' => new TelegramFile(fileBytes($bytes), 'a.pdf', 'application/pdf')]);
        $this->fail('no error came');
    } catch (TelegramTransportError $e) {
        expect($e->mayHaveArrived)->toBe($mayHaveArrived)->and($e->getMessage())->not->toContain(SEND_FILE_TOKEN);
    }
})->with(['half of it' => [0.5, false], 'all of it' => [1.0, true]]);

it('an upload has its length and its own time limit, and goes out on a new connection', function (): void {
    $seen = [];
    $handler = static function (Request $request, array $options) use (&$seen) {
        $seen = ['type' => $request->getHeaderLine('Content-Type'), 'size' => $request->getBody()->getSize(), 'timeout' => $options['timeout'], 'curl' => $options['curl'] ?? []];

        return GuzzleHttp\Promise\Create::promiseFor(new Response(200, [], '{"ok":true,"result":{"message_id":7}}'));
    };
    $api = new TelegramBotApi(new Client(['handler' => $handler, 'timeout' => 30]), 'http://api.invalid');

    expect($api->call(SEND_FILE_TOKEN, 'sendPhoto', ['chat_id' => 'c', 'photo' => new TelegramFile(fileBytes('xyz'), 'a.jpg', 'image/jpeg')]))->toBe(['message_id' => 7])
        ->and($seen['type'])->toStartWith('multipart/form-data; boundary=')
        ->and($seen['size'])->toBeGreaterThan(3)
        ->and($seen['timeout'])->toBe(50)
        ->and($seen['curl'])->toBe([CURLOPT_FRESH_CONNECT => true]);
});

it('FR-22: the words under a file are changed with the caption method; asking twice for one change is one change', function (): void {
    $api = new ScriptedTelegramApi;
    $adapter = sendFileAdapter($api);
    expect($adapter)->toBeInstanceOf(SupportsEdit::class);
    $adapter->editMessage('c', '12', telegramDocument('new words'));
    $adapter->editMessage('c', '13', DeliverablePayload::text('new text'));
    $api->script(TelegramApiError::fromResponse('editMessageText', 400, ['description' => 'Bad Request: message is not modified: specified new message content is exactly the same']));
    $api->script(TelegramApiError::fromResponse('deleteMessage', 400, ['description' => 'Bad Request: message to delete not found']));

    expect($api->calls[0]['method'])->toBe('editMessageCaption')->and($api->calls[0]['params'])->toBe(['chat_id' => 'c', 'message_id' => 12, 'caption' => 'new words'])
        ->and($api->calls[1]['method'])->toBe('editMessageText')
        ->and($adapter->editMessage('c', '13', DeliverablePayload::text('new text'))->state)->toBe(SendState::Sent)
        ->and($adapter->deleteMessage('c', '13')->state)->toBe(SendState::Sent);
});
