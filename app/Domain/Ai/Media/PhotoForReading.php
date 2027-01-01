<?php

declare(strict_types=1);

namespace App\Domain\Ai\Media;

use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use Throwable;

/** The picture as it goes to the provider: small enough to pay for, large enough to read a receipt. */
final class PhotoForReading
{
    private const LONGEST_SIDE = 1600;

    /** An open picture takes four bytes for each pixel, and a worker has 128 MB for everything. */
    private const MOST_PIXELS = 16_000_000;

    /** @return string|null the JPEG, or null when this is not a picture that can be opened */
    public static function from(string $bytes): ?string
    {
        $size = @getimagesizefromstring($bytes);
        if ($size === false || $size[0] * $size[1] > self::MOST_PIXELS) {
            return null;
        }

        try {
            return (new ImageManager(new Driver))->decodeBinary($bytes)
                ->scaleDown(self::LONGEST_SIDE, self::LONGEST_SIDE)
                ->encodeUsingMediaType('image/jpeg', quality: 80)
                ->toString();
        } catch (Throwable) {
            return null;
        }
    }
}
