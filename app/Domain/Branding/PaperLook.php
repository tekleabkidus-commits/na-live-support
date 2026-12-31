<?php

declare(strict_types=1);

namespace App\Domain\Branding;

use App\Domain\Branding\Assets\BrandAssets;
use Throwable;

/**
 * What stands on paper and in files (Doc 16 FR-02, B7-S15): the company's name and its mark, printed
 * into the file itself, because a file has to be readable without this platform. Paper is white, so
 * it is always the logo for light ground.
 */
final class PaperLook
{
    public function __construct(private readonly ThemeStore $themes, private readonly BrandAssets $assets) {}

    /** @return array{product: string, company: string, logo: ?string} logo: the picture itself as a data address */
    public function now(): array
    {
        try {
            $payload = $this->themes->live()['payload'];
        } catch (Throwable) {
            return ['product' => '', 'company' => '', 'logo' => null]; // the paper is worth more than its head
        }
        $logo = null;
        foreach (array_filter([$payload['logo_light'], $payload['logo_dark']]) as $id) {
            $picture = $this->assets->read($id, 'png');
            if ($picture !== null) {
                $logo = 'data:image/png;base64,'.base64_encode($picture['bytes']);
                break;
            }
        }

        return ['product' => $payload['product_name'], 'company' => $payload['company_name'], 'logo' => $logo];
    }
}
