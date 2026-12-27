<?php

declare(strict_types=1);

namespace Tests\Support\Adapters;

use App\Domain\Telegram\Api\TelegramApi;
use App\Domain\Telegram\Api\TelegramApiError;
use Closure;
use Throwable;

/**
 * A TelegramApi that behaves like Telegram for the bot lifecycle: it remembers the
 * webhook, so getWebhookInfo answers with what setWebhook stored. `failing()` makes one
 * method refuse, by method name, however often it is called.
 */
final class FakeTelegramServer implements TelegramApi
{
    /** @var array<string, array<string, mixed>> token → the last accepted setWebhook params */
    public array $webhooks = [];

    /** @var list<string> */
    public array $methods = [];

    /** @var array<string, Closure(): Throwable> */
    private array $failures = [];

    public function __construct(public int $botId = 8144038607, public string $username = 'fixture_admin_bot') {}

    /** @param (Closure(): Throwable)|int|null $failure a Telegram error code, a throwable, or null to recover */
    public function failing(string $method, Closure|int|null $failure): void
    {
        if ($failure === null) {
            unset($this->failures[$method]);

            return;
        }
        $this->failures[$method] = is_int($failure)
            ? static fn (): Throwable => TelegramApiError::fromResponse($method, $failure, ['ok' => false, 'error_code' => $failure, 'description' => 'fixture refusal'])
            : $failure;
    }

    public function call(string $botToken, string $method, array $params = []): array
    {
        $this->methods[] = $method;
        if (isset($this->failures[$method])) {
            throw ($this->failures[$method])();
        }

        switch ($method) {
            case 'getMe':
                return ['id' => $this->botId, 'is_bot' => true, 'first_name' => 'Fixture Bot', 'username' => $this->username];
            case 'setWebhook':
                $this->webhooks[$botToken] = $params;
                break;
            case 'deleteWebhook':
                unset($this->webhooks[$botToken]);
                break;
            case 'getWebhookInfo':
                return ['url' => $this->webhooks[$botToken]['url'] ?? ''];
        }

        return ['value' => true];
    }

    public function fileUrl(string $botToken, string $filePath): string
    {
        return 'fixture://file/'.$filePath;
    }
}
