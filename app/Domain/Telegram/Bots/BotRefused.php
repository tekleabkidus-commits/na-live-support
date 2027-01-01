<?php

declare(strict_types=1);

namespace App\Domain\Telegram\Bots;

use DomainException;

/** The bot registry said no (FR-01/FR-04/FR-06). `reason` picks the words the admin reads (telegram.error.*). */
final class BotRefused extends DomainException
{
    public const NOT_A_BOT = 'not_a_bot';

    public const OTHER_MODE = 'other_mode';

    public const LIVE_CONNECTIONS = 'live_connections';

    public const METHOD_CONFIRM = 'method_confirm';

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
