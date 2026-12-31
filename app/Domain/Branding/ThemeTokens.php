<?php

declare(strict_types=1);

namespace App\Domain\Branding;

use App\Support\Theme\ContrastValidator;

/**
 * The colors of a look on the screen (Doc 16 T-01, §12): three tokens of the company become the
 * platform's CSS variables, for light and for dark. The colors that carry a meaning (states,
 * priorities, reply times, notes, the mark of the AI) are not in here, so no look can reach them.
 *
 * Dark is made from the same three: a shade of the same color that can be read on the dark page.
 * A company chooses one color and never has to choose a second one for the night.
 *
 * @phpstan-import-type Payload from ThemePayload
 */
final class ThemeTokens
{
    /** Fixed ground of the platform, from resources/css/design-tokens.css: what a company's color is read against. */
    public const LIGHT = ['panel' => '#ffffff', 'ink' => '#1d1c18', 'secondary' => '#4a4842', 'muted' => '#6b675d', 'danger' => '#b32b2b'];

    public const DARK = ['page' => '#141412', 'panel' => '#1c1c19', 'ink' => '#171714'];

    public function __construct(private readonly ContrastValidator $contrast) {}

    /**
     * @param  Payload  $payload
     * @return array{light: array<string, string>, dark: array<string, string>}
     */
    public function of(array $payload): array
    {
        $colors = $payload['colors'];
        $light = $dark = [];
        if ($colors['surface'] !== ThemePayload::COLORS['surface']) {
            $light['--ds-page-bg'] = $colors['surface'];
        }
        // The platform's own near-black has a dark twin that was drawn; a company's color gets one that is worked out.
        if ($colors['primary'] !== ThemePayload::COLORS['primary']) {
            [$night, $on] = $this->night($colors['primary']);
            $light += ['--ds-accent' => $colors['primary'], '--ds-accent-contrast' => '#ffffff'];
            $dark += ['--ds-accent' => $night, '--ds-accent-contrast' => $on];
        }
        [$night, $on] = $this->night($colors['accent']);
        $light += ['--ds-brand-accent' => $colors['accent'], '--ds-brand-accent-contrast' => '#ffffff'];
        $dark += ['--ds-brand-accent' => $night, '--ds-brand-accent-contrast' => $on];

        return ['light' => $light, 'dark' => $dark];
    }

    /** @param Payload $payload */
    public function css(array $payload): string
    {
        $tokens = $this->of($payload);

        return ':root{'.self::write($tokens['light']).'--brand-font:'.ThemePayload::FONTS[$payload['font']].';}'
            ."[data-theme='dark']{".self::write($tokens['dark']).'}';
    }

    /** @return array{0: string, 1: string} the shade for the dark page, and what is written on it */
    public function night(string $color): array
    {
        $shade = $this->contrast->suggest($color, self::DARK['panel']);
        $on = ContrastValidator::ratio('#ffffff', $shade) >= ContrastValidator::AA_TEXT ? '#ffffff' : self::DARK['ink'];

        return [$shade, $on];
    }

    /** @param array<string, string> $tokens */
    private static function write(array $tokens): string
    {
        $out = '';
        foreach ($tokens as $name => $value) {
            $out .= $name.':'.$value.';';
        }

        return $out;
    }
}
