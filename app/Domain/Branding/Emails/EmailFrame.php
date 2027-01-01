<?php

declare(strict_types=1);

namespace App\Domain\Branding\Emails;

use App\Domain\Branding\Assets\BrandAssets;
use App\Domain\Branding\ThemePayload;
use App\Support\Tenancy\TenantContext;

/**
 * What stands around the words of every email (Doc 16 FR-01, B7-S14 N01): mark, address, legal
 * line, copyright, links and the color of the button, in one language. Read while the company is
 * known, because the worker that sends the mail knows no company; so an email that already waits
 * keeps the look it was written with.
 *
 * @phpstan-import-type Payload from ThemePayload
 */
final class EmailFrame
{
    /** @param list<array{label: string, url: string}> $links */
    public function __construct(
        public readonly string $product,
        public readonly string $company,
        public readonly ?string $logo,
        public readonly string $primary,
        public readonly string $address,
        public readonly string $legal,
        public readonly string $copyright,
        public readonly array $links,
    ) {}

    /** The platform's own frame, for an email that belongs to no company or was written by an older release. */
    public static function platform(string $product): self
    {
        return new self($product, $product, null, ThemePayload::COLORS['primary'], '', '', '', []);
    }

    /**
     * @param  Payload  $payload
     * @param  list<string>  $chain  the languages a text is looked for in, the wanted one first
     */
    public static function of(array $payload, array $chain, BrandAssets $assets, TenantContext $context): self
    {
        $logo = $payload['logo_light'];
        $links = [];
        foreach ($payload['links'] as $link) {
            if (str_starts_with($link['url'], 'https://')) {
                $links[] = ['label' => self::first($link['label'], $chain) ?: (string) parse_url($link['url'], PHP_URL_HOST), 'url' => $link['url']];
            }
        }

        return new self(
            $payload['product_name'], $payload['company_name'],
            // Mail programs show pixels and no drawings. Without pixels the name stands there as text: a real fallback, not a gap.
            $logo !== null && $assets->hasPixels($logo) ? url(BrandAssets::address($logo, 'png')) : null,
            $payload['colors']['primary'],
            self::first($payload['email']['address'], $chain), self::first($payload['email']['legal'], $chain),
            self::first($payload['copyright'], $chain) ?: '© '.now()->year.' '.$payload['company_name'], $links,
        );
    }

    /**
     * @param  array<string, string>  $texts
     * @param  list<string>  $chain
     */
    public static function first(array $texts, array $chain): string
    {
        foreach ($chain as $language) {
            if (trim($texts[$language] ?? '') !== '') {
                return $texts[$language];
            }
        }

        return '';
    }
}
