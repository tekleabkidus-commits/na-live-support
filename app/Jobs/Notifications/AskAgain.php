<?php

declare(strict_types=1);

namespace App\Jobs\Notifications;

use App\Domain\Notifications\Choices;
use App\Domain\Notifications\Families;
use App\Domain\Notifications\NotificationGate;
use App\Support\Tenancy\TenantAware;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Doc 16 FS-05: what a person wants could not be read when something happened, so the bell got it and the
 * email and the SMS waited. This asks again. The gate takes each event once for each person and way, so the
 * bell does not ring a second time.
 */
final class AskAgain implements ShouldQueue
{
    use Dispatchable, Queueable, TenantAware;

    public int $tries = 6;

    /** @param array<string, mixed> $facts */
    public function __construct(
        public readonly string $category,
        public readonly string $userId,
        public readonly string $eventId,
        public readonly array $facts,
        public readonly ?string $ticketId,
        public readonly ?string $conversationId,
    ) {
        $this->captureTenant();
        $this->onQueue('mail');
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300, 900, 3600, 10800];
    }

    public function handle(Choices $choices, NotificationGate $gate): void
    {
        $choices->now($this->userId, Families::of($this->category)); // still away: this throws, and the queue tries later
        $gate->tell($this->category, $this->userId, $this->eventId, $this->facts, $this->ticketId, $this->conversationId);
    }
}
