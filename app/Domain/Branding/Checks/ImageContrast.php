<?php

declare(strict_types=1);

namespace App\Domain\Branding\Checks;

use App\Support\Theme\ContrastValidator;
use GdImage;

/**
 * Doc 16 EC-09 (B7-S13 M04): the one place where text stands on a picture. The card has its own
 * ground; the language buttons under it and the line at the foot of the page do not. So exactly
 * those places are measured, in the original, on a computer and on a phone, and the brightest
 * patch counts: a line of text is as readable as its worst word.
 *
 * On a picture that text is always white, so a dark cover is what helps, and the smallest one
 * that is enough is offered.
 *
 * @phpstan-type Region array{key: string, screen: 'computer'|'phone', ratio: float, passes: bool}
 */
final class ImageContrast
{
    /** Where the texts stand, in parts of the screen: left, top, right, bottom. Resources/js Components/Auth/SignInScene.vue draws them there. */
    private const REGIONS = [
        'computer' => ['size' => [1440, 900], 'languages' => [0.42, 0.85, 0.58, 0.925], 'foot' => [0.12, 0.925, 0.88, 1.0]],
        'phone' => ['size' => [375, 812], 'languages' => [0.15, 0.80, 0.85, 0.88], 'foot' => [0.0, 0.89, 1.0, 1.0]],
    ];

    /** The side of one patch on the screen, about the size of a letter pair. */
    private const PATCH = 16;

    /** @return list<Region> */
    public function regions(GdImage $image, int $scrim): array
    {
        $regions = [];
        foreach (self::REGIONS as $screen => $places) {
            foreach (['languages', 'foot'] as $key) {
                $ratio = ContrastValidator::ratio('#ffffff', self::under($this->brightest($image, $places['size'], $places[$key]), $scrim));
                $regions[] = ['key' => $key, 'screen' => $screen, 'ratio' => floor($ratio * 100) / 100, 'passes' => $ratio >= ContrastValidator::AA_TEXT];
            }
        }

        return $regions;
    }

    /** The lightest cover, in steps of ten and from forty on, with which every place can be read; at ninety even white can. */
    public function scrim(GdImage $image): int
    {
        for ($scrim = 40; $scrim < 90; $scrim += 10) {
            if (array_filter($this->regions($image, $scrim), static fn (array $r): bool => ! $r['passes']) === []) {
                return $scrim;
            }
        }

        return 90;
    }

    /**
     * The picture fills the screen and is cut at the longer side ("cover"), so a place on the screen
     * is first found in the picture.
     *
     * @param  array{0: int, 1: int}  $screen
     * @param  array{0: float, 1: float, 2: float, 3: float}  $place
     * @return array{0: int, 1: int, 2: int}
     */
    private function brightest(GdImage $image, array $screen, array $place): array
    {
        [$width, $height] = [imagesx($image), imagesy($image)];
        $scale = max($screen[0] / $width, $screen[1] / $height);
        [$cutX, $cutY] = [($width * $scale - $screen[0]) / 2, ($height * $scale - $screen[1]) / 2];
        $x = (int) max(0, floor(($place[0] * $screen[0] + $cutX) / $scale));
        $y = (int) max(0, floor(($place[1] * $screen[1] + $cutY) / $scale));
        $w = (int) max(1, min($width - $x, ceil(($place[2] - $place[0]) * $screen[0] / $scale)));
        $h = (int) max(1, min($height - $y, ceil(($place[3] - $place[1]) * $screen[1] / $scale)));

        // Made smaller to one pixel for each patch: the average of what lies under a letter pair.
        $columns = max(1, (int) round(($place[2] - $place[0]) * $screen[0] / self::PATCH));
        $rows = max(1, (int) round(($place[3] - $place[1]) * $screen[1] / self::PATCH));
        $patches = imagecreatetruecolor($columns, $rows);
        imagecopyresampled($patches, $image, 0, 0, $x, $y, $columns, $rows, $w, $h);

        $worst = [0, 0, 0];
        $least = INF;
        for ($row = 0; $row < $rows; $row++) {
            for ($column = 0; $column < $columns; $column++) {
                $pixel = (int) imagecolorat($patches, $column, $row);
                $rgb = [($pixel >> 16) & 255, ($pixel >> 8) & 255, $pixel & 255];
                $ratio = ContrastValidator::ratio('#ffffff', self::hex($rgb));
                if ($ratio < $least) {
                    [$least, $worst] = [$ratio, $rgb];
                }
            }
        }

        return $worst;
    }

    /** @param array{0: int, 1: int, 2: int} $rgb */
    private static function under(array $rgb, int $scrim): string
    {
        return self::hex([(int) round($rgb[0] * (100 - $scrim) / 100), (int) round($rgb[1] * (100 - $scrim) / 100), (int) round($rgb[2] * (100 - $scrim) / 100)]);
    }

    /** @param array{0: int, 1: int, 2: int} $rgb */
    private static function hex(array $rgb): string
    {
        return sprintf('#%02x%02x%02x', ...$rgb);
    }
}
