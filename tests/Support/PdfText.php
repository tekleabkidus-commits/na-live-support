<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * What a person reads in a PDF that dompdf wrote: each line of each page, the words of a line from left to right. It knows
 * only what dompdf writes (packed page streams, one BT … ET for a piece of text), so that a test needs no program of the
 * machine it runs on.
 */
final class PdfText
{
    public static function of(string $pdf): string
    {
        $plain = self::plainFonts($pdf);
        $pages = [];
        preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $streams);
        foreach ($streams[1] as $stream) {
            $page = @gzuncompress($stream);
            if ($page === false || preg_match_all('/\bBT (-?[\d.]+) (-?[\d.]+) Td \/(F\d+) .*?\[(.*?)\] TJ ET/s', $page, $texts, PREG_SET_ORDER) === 0) {
                continue;
            }
            $lines = [];
            foreach ($texts as [, $x, $y, $font, $pieces]) {
                $lines[(string) round((float) $y)][] = [(float) $x, self::read($pieces, in_array($font, $plain, true))];
            }
            krsort($lines, SORT_NUMERIC);
            $pages[] = implode("\n", array_map(static function (array $line): string {
                usort($line, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

                // A space in another font is a piece of its own: it belongs between its two words.
                return str_replace(str_repeat(' ', 7), ' ', implode('   ', array_column($line, 1)));
            }, $lines));
        }

        return implode("\n\n", $pages);
    }

    /** @return list<string> the fonts whose bytes are letters; in every other one two bytes are one letter */
    private static function plainFonts(string $pdf): array
    {
        preg_match_all('/\/Subtype \/Type1\s+\/Name \/(F\d+)/', $pdf, $names);

        return $names[1];
    }

    private static function read(string $pieces, bool $plain): string
    {
        preg_match_all('/\(((?:[^()\\\\]|\\\\.)*)\)/s', $pieces, $found);
        $bytes = '';
        foreach ($found[1] as $piece) {
            $bytes .= preg_replace_callback('/\\\\(.)/s', static fn (array $m): string => ['n' => "\n", 'r' => "\r", 't' => "\t", 'f' => "\f", 'b' => "\x08"][$m[1]] ?? $m[1], $piece);
        }

        return mb_convert_encoding($bytes, 'UTF-8', $plain ? 'Windows-1252' : 'UTF-16BE');
    }
}
