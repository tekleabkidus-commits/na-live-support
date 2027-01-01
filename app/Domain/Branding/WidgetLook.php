<?php

declare(strict_types=1);

namespace App\Domain\Branding;

use Throwable;

/**
 * What the website chat takes from the look of the company (Doc 16 FR-01, NFR-01; Doc 13 FR-19): its
 * color where the widget was given none of its own, and the links of the footer. The Designer's own
 * color stays the stronger one: it was chosen for that website.
 */
final class WidgetLook
{
    public function __construct(private readonly ThemeStore $themes, private readonly PageLook $pages, private readonly ThemeTokens $tokens) {}

    /**
     * @param  array<string, mixed>  $config  a widget's settings
     * @return array<string, mixed> the same, with a color and its shade for the dark chat
     */
    public function on(array $config): array
    {
        $appearance = is_array($config['appearance'] ?? null) ? $config['appearance'] : [];
        $own = is_array($appearance['brand'] ?? null) ? ($appearance['brand']['accent'] ?? null) : null;
        $color = is_string($own) ? $own : $this->color();
        if ($color !== null && preg_match('/^#[0-9a-fA-F]{6}$/', $color) === 1) {
            // A color chosen on white is often too dark for the dark chat: there it is the shade that reads.
            $config['appearance'] = ['brand' => ['accent' => $color, 'accent_dark' => $this->tokens->night($color)[0]]] + $appearance;
        }

        return $config;
    }

    /** @return list<array{label: string, url: string}> */
    public function links(string $language): array
    {
        try {
            return $this->pages->facts($this->themes->live()['payload'], $language)['links'];
        } catch (Throwable) {
            return []; // a chat without links is a chat (FS-01)
        }
    }

    /** The company's color, or null while it is still the platform's own: the widget has that one already. */
    private function color(): ?string
    {
        try {
            $color = $this->themes->live()['payload']['colors']['primary'];
        } catch (Throwable) {
            return null;
        }

        return strcasecmp($color, ThemePayload::COLORS['primary']) === 0 ? null : $color;
    }
}
