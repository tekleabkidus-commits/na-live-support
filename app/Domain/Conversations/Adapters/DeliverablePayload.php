<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Adapters;

use InvalidArgumentException;

/**
 * The only content shape an adapter will ever serialize toward a customer
 * (Doc 04 SEC-07, BR-01, AC-04).
 *
 * Constructed exclusively through the named constructors below, each of which requires
 * a {@see DeliverableKind} — an enum with no Note/System case. That is the "type-level
 * construction" SEC-07 mandates: internal notes cannot produce this type, so no adapter
 * serialization path can ever carry one. Do not add a constructor that accepts a raw
 * kind string or a Message row; the conversion point is
 * {@see DeliverableKind::fromMessageKind()} and it refuses staff-internal kinds.
 */
final class DeliverablePayload
{
    /**
     * @param  list<OutboundMedia>  $media
     * @param  list<array{text: string, value: string, url?: string}>  $buttons  rendered only where
     *                                                                           Capabilities::$supportsButtons; core falls back per FR-09, never
     *                                                                           the adapter. With a url the button opens a page and has no value
     * @param  list<list<string>>  $keyboard  rows of texts the customer can press and that come back as a typed
     *                                        message (ADR 0081); a channel without it ignores it
     */
    private function __construct(
        public readonly DeliverableKind $kind,
        public readonly ?string $body,
        public readonly array $media,
        public readonly array $buttons,
        public readonly array $keyboard = [],
    ) {}

    /**
     * @param  list<array{text: string, value: string, url?: string}>  $buttons
     * @param  list<list<string>>  $keyboard
     */
    public static function text(string $body, array $buttons = [], array $keyboard = []): self
    {
        if ($body === '') {
            throw new InvalidArgumentException('a text payload requires a non-empty body.');
        }

        return new self(DeliverableKind::Text, $body, [], $buttons, $keyboard);
    }

    /**
     * A stored text with what the customer can press on it: `channel_meta.buttons` and
     * `channel_meta.keyboard`, written by the sender at compose time (ADR 0081). Anything of
     * another shape is left out: a wrong button must not stop the text.
     *
     * @param  array<string, mixed>  $channelMeta
     */
    public static function textWithMeta(string $body, array $channelMeta): self
    {
        $buttons = [];
        foreach (is_array($channelMeta['buttons'] ?? null) ? $channelMeta['buttons'] : [] as $button) {
            if (! is_array($button) || ! is_string($button['text'] ?? null) || $button['text'] === '') {
                continue;
            }
            $url = $button['url'] ?? null;
            $value = $button['value'] ?? null;
            if (is_string($url) && $url !== '') {
                $buttons[] = ['text' => $button['text'], 'value' => '', 'url' => $url];
            } elseif (is_string($value) && $value !== '') {
                $buttons[] = ['text' => $button['text'], 'value' => $value];
            }
        }

        $keyboard = [];
        foreach (is_array($channelMeta['keyboard'] ?? null) ? $channelMeta['keyboard'] : [] as $row) {
            $labels = is_array($row) ? array_values(array_filter($row, static fn (mixed $label): bool => is_string($label) && $label !== '')) : [];
            if ($labels !== []) {
                $keyboard[] = $labels;
            }
        }

        return self::text($body, $buttons, $keyboard);
    }

    public static function media(DeliverableKind $kind, OutboundMedia $item, ?string $caption = null): self
    {
        if ($kind === DeliverableKind::Text) {
            throw new InvalidArgumentException('a media payload requires a media kind; use text().');
        }

        return new self($kind, $caption, [$item], []);
    }
}
