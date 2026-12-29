<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Inbound;

use App\Domain\Conversations\Adapters\NormalizedInbound;
use App\Models\Conversation;
use Closure;

/**
 * What a channel must do in the SAME transaction as a customer's message, before
 * `message.received` tells everybody about it. Most channels have nothing to do.
 *
 * N-20: keyed on the channel name through a registry, never a conditional in core
 * (the InboundAuthorResolvers pattern). Never called for a message written by the
 * staff side, nor for a blocked conversation (Doc 04 FR-11: stored, nothing else).
 */
final class CustomerMessageHooks
{
    /** @var array<string, Closure(Conversation, NormalizedInbound): void> */
    private array $hooks = [];

    /** @param Closure(Conversation, NormalizedInbound): void $hook */
    public function register(string $channel, Closure $hook): void
    {
        $this->hooks[$channel] = $hook;
    }

    public function run(string $channel, Conversation $conversation, NormalizedInbound $inbound): void
    {
        if (isset($this->hooks[$channel])) {
            ($this->hooks[$channel])($conversation, $inbound);
        }
    }
}
