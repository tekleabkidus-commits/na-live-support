<?php

declare(strict_types=1);

namespace App\Domain\Telegram\Direct;

use App\Domain\Conversations\Outbound\ComposeOutbound;
use App\Models\Conversation;

/**
 * Every answer of the bot itself leaves here, through the one compose door and its lane (Doc 04
 * FR-12/FR-15), never from the inbound job directly. Its author is `system`: no person wrote it, and
 * neither did the AI, so it stops no reply clock and counts as no answer.
 *
 * The shape follows the line the customer is on (FR-27, Doc 04 FR-09): buttons in the bot's own chat,
 * numbers in the text on a business account. The numbers are part of the text, so the agent reads in
 * the thread exactly what the customer got.
 */
final class BotReply
{
    public function __construct(private readonly ComposeOutbound $outbound) {}

    public static function onBusinessLine(Conversation $conversation): bool
    {
        return is_string($conversation->business_connection_id) && $conversation->business_connection_id !== '';
    }

    /**
     * @param  string  $key  the idempotency key: the same update twice gives one answer (C-09)
     * @param  string  $says  what this message is, for the next one to know
     * @param  list<array<string, mixed>>  $choices  each with `text`; the rest says what happens (BotTurn::choose)
     * @param  bool  $numbers  false: a typed number is not a choice here (a form asks for an amount)
     * @param  list<list<string>>  $keyboard  the main menu, only drawn in the bot's own chat
     * @param  array<string, mixed>  $extra  more for the next message to know (Offers); `choices` here are
     *                                       understood when typed, and not drawn
     * @param  list<array{text: string, url: string}>  $links
     */
    public function send(
        Conversation $conversation,
        string $language,
        string $key,
        string $says,
        string $text,
        array $choices = [],
        bool $numbers = true,
        array $keyboard = [],
        array $extra = [],
        array $links = [],
        string $author = 'system',
    ): void {
        $meta = ['bot' => $extra + ['says' => $says, 'choices' => $choices, 'numbers' => $numbers]];

        if (self::onBusinessLine($conversation)) {
            if ($choices !== [] && $numbers) {
                $text .= "\n\n".self::numbered($choices)."\n\n".__('workflow.flow.choose_number', [], $language);
            }
        } else {
            $buttons = [];
            foreach ($choices as $i => $choice) {
                $buttons[] = ['text' => is_string($choice['text'] ?? null) ? $choice['text'] : '', 'value' => ButtonPress::CHOICE.($i + 1)];
            }
            $meta += array_filter(['buttons' => [...$links, ...$buttons], 'keyboard' => $keyboard]);
        }

        $this->outbound->compose($conversation, $author, null, 'text', $text, $key, $meta);
    }

    /** @param list<array<string, mixed>> $choices */
    private static function numbered(array $choices): string
    {
        $lines = [];
        foreach ($choices as $i => $choice) {
            $lines[] = ($i + 1).'. '.(is_string($choice['text'] ?? null) ? $choice['text'] : '');
        }

        return implode("\n", $lines);
    }
}
