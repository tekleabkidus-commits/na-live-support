<?php

declare(strict_types=1);

use App\Domain\Conversations\Adapters\DeliverablePayload;
use App\Domain\Conversations\Adapters\OutboundMessage;
use App\Domain\Telegram\Api\TelegramApi;
use App\Domain\Telegram\TelegramAdapter;

/*
|--------------------------------------------------------------------------
| ADR 0081 — what the customer can press, from the stored message to Telegram's reply_markup
|--------------------------------------------------------------------------
*/

/**
 * @param  array<string, mixed>  $stored  channel_meta of the message
 * @param  array<string, mixed>  $context  the line it goes out on
 * @return array<string, mixed> what Telegram was asked
 */
function drawn(array $stored, array $context = []): array
{
    $api = new class implements TelegramApi
    {
        /** @var array<string, mixed> */
        public array $params = [];

        public function call(string $botToken, string $method, array $params = []): array
        {
            $this->params = $params;

            return ['message_id' => 1];
        }

        public function fileUrl(string $botToken, string $filePath): string
        {
            return '';
        }
    };
    $adapter = new TelegramAdapter($api, app(App\Domain\Conversations\Adapters\AdapterRegistry::class)->adapter('telegram')->capabilities(), 'bot-key', static fn (): string => 'fixture-token', callbackData: static fn (string $bot, string $key): string => $key.':1:mac');
    $adapter->send(new OutboundMessage('5', DeliverablePayload::textWithMeta('Hello', $stored), channelMeta: $context, idempotencyKey: 'key'));

    return $api->params;
}

it('a text without anything to press is sent as it always was', function (): void {
    expect(drawn([]))->toBe(['chat_id' => '5', 'text' => 'Hello'])
        ->and(DeliverablePayload::textWithMeta('Hello', []))->toEqual(DeliverablePayload::text('Hello'));
});

it('short labels share a row, a label with words has its own; a link has a url and no data', function (): void {
    expect(drawn(['buttons' => [['text' => '1', 'value' => '~1'], ['text' => '2', 'value' => '~2']]])['reply_markup'])
        ->toBe(['inline_keyboard' => [[['text' => '1', 'callback_data' => '~1:1:mac'], ['text' => '2', 'callback_data' => '~2:1:mac']]]])
        ->and(drawn(['buttons' => [['text' => 'Open', 'url' => 'https://a.example'], ['text' => 'Person', 'value' => '~1']]])['reply_markup'])
        ->toBe(['inline_keyboard' => [[['text' => 'Open', 'url' => 'https://a.example']], [['text' => 'Person', 'callback_data' => '~1:1:mac']]]]);
});

it('a keyboard is drawn when there are no buttons', function (): void {
    expect(drawn(['keyboard' => [['A', 'B'], ['C']]])['reply_markup'])->toBe([
        'keyboard' => [[['text' => 'A'], ['text' => 'B']], [['text' => 'C']]], 'resize_keyboard' => true, 'is_persistent' => true,
    ]);
});

it('T-01: on behalf of a business account nothing is drawn', function (): void {
    expect(drawn(['buttons' => [['text' => '1', 'value' => '~1']], 'keyboard' => [['A']]], ['business_connection_id' => 'line-1']))->not->toHaveKey('reply_markup');
});

it('a wrong button never stops the text: other shapes, data that is too long, and data that was not signed here are left out', function (): void {
    expect(drawn(['buttons' => ['x', ['text' => ''], ['text' => 'no value'], ['text' => 'long', 'value' => str_repeat('k', 60)], ['text' => 'raw', 'value' => 'menu:1:mac']], 'keyboard' => ['x', [1, '']]]))
        ->toBe(['chat_id' => '5', 'text' => 'Hello']);
});
