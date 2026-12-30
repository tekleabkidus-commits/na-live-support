<?php

declare(strict_types=1);

namespace App\Domain\Ai\KillSwitch;

use App\Models\Conversation;
use Illuminate\Support\Facades\DB;

/**
 * FR-18: WHOSE work it is — the surface, and the channel and bot (or widget) it is done for.
 * Work for one conversation has that conversation's channel and bot; work for the whole company
 * has neither, and only the all-channels switch stops it.
 */
final class SwitchScope
{
    private function __construct(
        public readonly string $surface,
        public readonly ?string $channel,
        public readonly ?string $endpointRef,
    ) {}

    public static function conversation(string $surface, Conversation $conversation): self
    {
        return new self($surface, $conversation->channel, $conversation->channel_ref_id);
    }

    public static function conversationId(string $surface, string $conversationId): self
    {
        /** @var object{channel: string, channel_ref_id: string}|null $row */
        $row = DB::table('conversations')->where('id', $conversationId)->first(['channel', 'channel_ref_id']);

        return new self($surface, $row?->channel, $row?->channel_ref_id);
    }

    public static function wholeCompany(string $surface): self
    {
        return new self($surface, null, null);
    }
}
