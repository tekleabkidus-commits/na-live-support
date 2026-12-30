<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Outbound;

use App\Models\Message;

/** What the compose door did: the message, and whether THIS call created it (Doc 04 T-03). */
final readonly class ComposeResult
{
    public function __construct(public Message $message, public bool $created) {}
}
