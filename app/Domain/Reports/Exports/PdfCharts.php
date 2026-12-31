<?php

declare(strict_types=1);

namespace App\Domain\Reports\Exports;

/** Lines for the drawn file: the ink ramp, the dashes and the marks of the chart set (B1-DS addendum B5, §A), on paper. */
final class PdfCharts
{
    public const INK = ['#22211D', '#56534A', '#7E7A6E', '#A29D91', '#C2BDB2', '#DEDAD1'];

    private const DASH = ['', '7 3', '2 3', '10 4', '5 2 1 2', '1 4'];

    /** Seven steps from light to dark, each with the ink that can be read on it. */
    private const HEAT = [['#F2F0EB', '#6B675D'], ['#E6E3DB', '#4A4842'], ['#C2BDB2', '#22211D'], ['#A29D91', '#22211D'], ['#6B675D', '#FFFFFF'], ['#56534A', '#FFFFFF'], ['#22211D', '#FFFFFF']];

    /**
     * A gap in the values stays a gap in the line: no data is not zero.
     *
     * @param  list<list<float|null>>  $series
     */
    public static function lines(array $series, int $points, float $top, int $width = 700, int $height = 130): string
    {
        $pad = 6;
        $x = static fn (int $i): float => $points < 2 ? $width / 2 : $pad + $i * ($width - 2 * $pad) / ($points - 1);
        $y = static fn (float $value): float => $height - $pad - max(0.0, min(1.0, $value / $top)) * ($height - 2 * $pad);
        $svg = '';
        foreach ([0.0, 0.5, 1.0] as $part) {
            $at = round($y($part * $top), 1);
            $svg .= "<line x1=\"0\" y1=\"{$at}\" x2=\"{$width}\" y2=\"{$at}\" stroke=\"#DEDAD1\" stroke-width=\"0.6\"/>";
        }
        // The first series is drawn last, on top of the others.
        for ($n = count($series) - 1; $n >= 0; $n--) {
            $ink = self::INK[$n % 6];
            $path = '';
            $pen = false;
            $marks = '';
            foreach ($series[$n] as $i => $value) {
                if ($value === null) {
                    $pen = false;

                    continue;
                }
                $px = round($x($i), 1);
                $py = round($y($value), 1);
                $alone = ! $pen && ($series[$n][$i + 1] ?? null) === null;
                $path .= ($pen ? 'L' : 'M')."{$px} {$py} ";
                $pen = true;
                if ($points <= 40 || $alone) {
                    $marks .= self::mark($n, $px, $py, $ink);
                }
            }
            $dash = self::DASH[$n % 6];
            $svg .= $path === '' ? '' : "<path d=\"{$path}\" fill=\"none\" stroke=\"{$ink}\" stroke-width=\"1.6\"".($dash === '' ? '' : " stroke-dasharray=\"{$dash}\"").'/>'.$marks;
        }

        return self::image($svg, $width, $height);
    }

    /** The key of one series: its dash and its mark. */
    public static function swatch(int $n): string
    {
        $dash = self::DASH[$n % 6];
        $ink = self::INK[$n % 6];

        return self::image("<line x1=\"0\" y1=\"6\" x2=\"26\" y2=\"6\" stroke=\"{$ink}\" stroke-width=\"1.6\"".($dash === '' ? '' : " stroke-dasharray=\"{$dash}\"").'/>'.self::mark($n, 13, 6, $ink), 26, 12);
    }

    /** @return array{0: string, 1: string} the colour of a cell and the ink on it */
    public static function heat(float $value, float $top): array
    {
        return self::HEAT[$top <= 0 || $value <= 0 ? 0 : max(1, min(6, (int) ceil($value / $top * 6)))];
    }

    private static function mark(int $n, float $x, float $y, string $ink): string
    {
        $r = 2.6;
        $poly = static fn (string $points): string => "<polygon points=\"{$points}\" fill=\"{$ink}\"/>";

        return match ($n % 6) {
            0 => "<circle cx=\"{$x}\" cy=\"{$y}\" r=\"{$r}\" fill=\"{$ink}\"/>",
            1 => $poly($x.','.($y - 3).' '.($x + 3).','.($y + 2.5).' '.($x - 3).','.($y + 2.5)),
            2 => '<rect x="'.($x - 2.4).'" y="'.($y - 2.4)."\" width=\"4.8\" height=\"4.8\" fill=\"{$ink}\"/>",
            3 => $poly($x.','.($y - 3.4).' '.($x + 3.4).','.$y.' '.$x.','.($y + 3.4).' '.($x - 3.4).','.$y),
            4 => '<path d="M'.($x - 3)." {$y} L".($x + 3)." {$y} M{$x} ".($y - 3)." L{$x} ".($y + 3)."\" stroke=\"{$ink}\" stroke-width=\"1.6\"/>",
            default => '<path d="M'.($x - 2.4).' '.($y - 2.4).' L'.($x + 2.4).' '.($y + 2.4).' M'.($x - 2.4).' '.($y + 2.4).' L'.($x + 2.4).' '.($y - 2.4)."\" stroke=\"{$ink}\" stroke-width=\"1.6\"/>",
        };
    }

    private static function image(string $body, int $width, int $height): string
    {
        return 'data:image/svg+xml;base64,'.base64_encode("<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"{$width}\" height=\"{$height}\" viewBox=\"0 0 {$width} {$height}\">{$body}</svg>");
    }
}
