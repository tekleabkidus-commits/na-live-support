<?php

declare(strict_types=1);

namespace App\Domain\Branding\Checks;

use App\Domain\Branding\ThemePayload;
use App\Domain\Branding\ThemeTokens;
use App\Support\Theme\ContrastValidator;

/**
 * Doc 16 FR-04, BR-02 (B7-S12 L04): every pair of colors a company's choice can bring together,
 * light and dark, with its ratio. It is the check of Doc 13's designer (A-62) over more pairs, and
 * like there no method takes a "but let it through".
 *
 * @phpstan-import-type Payload from ThemePayload
 *
 * @phpstan-type Pair array{key: string, theme: 'light'|'dark', fg: string, bg: string, ratio: float, needs: float, passes: bool, token: ?string}
 */
final class ContrastMatrix
{
    public function __construct(private readonly ContrastValidator $contrast, private readonly ThemeTokens $tokens) {}

    /**
     * @param  Payload  $payload
     * @return list<Pair> fourteen, in the order of the page
     */
    public function pairs(array $payload): array
    {
        ['primary' => $primary, 'accent' => $accent, 'surface' => $surface] = $payload['colors'];
        $light = ThemeTokens::LIGHT;
        $dark = ThemeTokens::DARK;
        // The platform's own near-black has a drawn twin in the dark; every other color gets a shade of itself.
        [$night, $onNight] = $primary === ThemePayload::COLORS['primary'] ? ['#eceae4', '#171714'] : $this->tokens->night($primary);
        [$accentNight, $onAccentNight] = $this->tokens->night($accent);
        $text = ContrastValidator::AA_TEXT;
        $large = ContrastValidator::AA_LARGE;

        $pairs = [
            $this->pair('white_on_primary', 'light', $light['panel'], $primary, $text, 'primary'),
            $this->pair('primary_on_surface', 'light', $primary, $surface, $text, 'primary'),
            $this->pair('primary_on_white', 'light', $primary, $light['panel'], $text, 'primary'),
            $this->pair('white_on_accent', 'light', $light['panel'], $accent, $text, 'accent'),
            $this->pair('accent_on_surface', 'light', $accent, $surface, $large, 'accent'),
            $this->pair('ink_on_surface', 'light', $light['ink'], $surface, $text, 'surface'),
            $this->pair('secondary_on_surface', 'light', $light['secondary'], $surface, $text, 'surface'),
            $this->pair('muted_on_surface', 'light', $light['muted'], $surface, $text, 'surface'),
            $this->pair('danger_on_surface', 'light', $light['danger'], $surface, $text, 'surface'),
            $this->pair('ink_on_login', 'light', $light['ink'], $payload['login']['color'], $text, 'login'),
            $this->pair('text_on_primary', 'dark', $onNight, $night, $text, null),
            $this->pair('primary_on_page', 'dark', $night, $dark['page'], $text, null),
            $this->pair('text_on_accent', 'dark', $onAccentNight, $accentNight, $text, null),
            $this->pair('accent_on_panel', 'dark', $accentNight, $dark['panel'], $large, null),
        ];
        if ($payload['login']['background'] === 'image') {
            // The picture is measured where the text stands (ImageContrast); the color under it is not seen.
            $pairs = array_values(array_filter($pairs, static fn (array $pair): bool => $pair['key'] !== 'ink_on_login'));
        }

        return $pairs;
    }

    /**
     * The nearest shade of the same color with which every pair of that color passes, so that one
     * press repairs all of them and not only the one that was looked at.
     *
     * @param  Payload  $payload
     */
    public function suggestion(array $payload, string $token): string
    {
        $surface = $payload['colors']['surface'];
        $light = ThemeTokens::LIGHT;
        $color = $token === 'login' ? $payload['login']['color'] : ($payload['colors'][$token] ?? '');
        $against = match ($token) {
            'primary' => [[$light['panel'], ContrastValidator::AA_TEXT], [$surface, ContrastValidator::AA_TEXT]],
            'accent' => [[$light['panel'], ContrastValidator::AA_TEXT], [$surface, ContrastValidator::AA_LARGE]],
            'surface' => array_map(static fn (string $ink): array => [$light[$ink], ContrastValidator::AA_TEXT], ['muted', 'danger', 'secondary', 'ink']),
            default => [[$light['ink'], ContrastValidator::AA_TEXT]],
        };
        foreach ($against as [$other, $needs]) {
            $color = $this->contrast->suggest($color, $other, $needs);
        }

        return $color;
    }

    /** @return Pair */
    private function pair(string $key, string $theme, string $fg, string $bg, float $needs, ?string $token): array
    {
        $ratio = ContrastValidator::ratio($fg, $bg);

        return ['key' => $key, 'theme' => $theme === 'dark' ? 'dark' : 'light', 'fg' => $fg, 'bg' => $bg, 'ratio' => floor($ratio * 100) / 100, 'needs' => $needs, 'passes' => $ratio >= $needs, 'token' => $token];
    }
}
