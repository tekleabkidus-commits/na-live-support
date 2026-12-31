<?php

declare(strict_types=1);

namespace Tests\Support\Telegram;

use App\Domain\Telegram\Api\TelegramApi;
use SensitiveParameter;

/**
 * The real Bot API client, with an ear: every call goes on to mock-telegram, and what was asked is
 * kept here too. So a test hears only its own bot, also when another suite uses the same mock at the
 * same moment. Each sent message gets a number of this scene.
 */
final class HearingApi implements TelegramApi
{
    /** @var list<array{method: string, params: array<string, mixed>, result: array<array-key, mixed>}> */
    public array $calls = [];

    private int $messages = 1000;

    public function __construct(private readonly TelegramApi $real) {}

    public function call(#[SensitiveParameter] string $token, string $method, array $params = []): array
    {
        $result = $this->real->call($token, $method, $params);
        if (isset($result['message_id'])) {
            $result['message_id'] = $this->messages++;
        }
        $this->calls[] = ['method' => $method, 'params' => $params, 'result' => $result];

        return $result;
    }

    public function fileUrl(#[SensitiveParameter] string $token, string $filePath): string
    {
        return $this->real->fileUrl($token, $filePath);
    }
}
