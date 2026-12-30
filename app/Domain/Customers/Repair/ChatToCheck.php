<?php

declare(strict_types=1);

namespace App\Domain\Customers\Repair;

/** One Business chat, the profile it is on and the profile of its own Telegram number. */
final readonly class ChatToCheck
{
    public function __construct(
        public string $chatId,
        /** The person's Telegram number (Doc 05 FR-11: the chat's id). */
        public string $number,
        public string $from,
        /** The profile that has this number; null = there is none yet. */
        public ?string $to,
        public int $tickets,
        /** A person has to look at it first. Why is not said: no output tells that a profile carries a mark. */
        public bool $forAPerson,
    ) {}
}
