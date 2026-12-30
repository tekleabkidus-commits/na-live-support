<?php

declare(strict_types=1);

use Illuminate\Support\Str;

/*
 * Doc 04 T-03 / Doc 07 FR-29: the page gives one idempotency key to one text AS THE SERVER
 * STORES IT. The server takes a fixed set of characters off both ends of every text (the
 * framework's trim, applied to every request); the page carries the same set in
 * resources/js/lib/sendSeries.ts. If the two ever differ, a text and its trimmed twin could
 * get two keys (the customer gets a reply twice) or two different texts one key (the second
 * is refused). This test reads the page's list and measures the framework's.
 */

/** @return list<int> every code point the page's list names */
function pageTrimList(): array
{
    $source = (string) file_get_contents(dirname(__DIR__, 3).'/resources/js/lib/sendSeries.ts');
    expect(preg_match('/export const SERVER_TRIMS[^=]*=\s*\[(.*?)\n\];/s', $source, $found))->toBe(1, 'the list is where this test reads it');
    preg_match_all('/\[0x([0-9a-f]+), 0x([0-9a-f]+)\]/', $found[1], $ranges, PREG_SET_ORDER);
    $points = [];
    foreach ($ranges as $range) {
        for ($point = hexdec($range[1]); $point <= hexdec($range[2]); $point++) {
            $points[] = (int) $point;
        }
    }
    sort($points);

    return $points;
}

it('T-03: the characters the page takes off the ends of a text before it gives the text its key are exactly the ones the server takes off', function (): void {
    $server = [];
    for ($point = 0; $point <= 0x10FFFF; $point++) {
        if ($point >= 0xD800 && $point <= 0xDFFF) {
            continue; // not characters
        }
        $char = mb_chr($point, 'UTF-8');
        if (Str::trim($char.'a'.$char) === 'a') {
            $server[] = $point;
        }
    }

    $hex = static fn (array $points): array => array_map(static fn (int $point): string => sprintf('U+%04X', $point), array_values($points));
    $page = pageTrimList();

    expect($hex(array_diff($server, $page)))->toBe([], 'the server trims characters the page does not: the same text could be sent under two keys')
        ->and($hex(array_diff($page, $server)))->toBe([], 'the page trims characters the server keeps: two texts could share one key')
        ->and(count($page))->toBe(65);
});

it('T-03: nothing is taken out of the MIDDLE of a text, by the server or by the list', function (): void {
    foreach (pageTrimList() as $point) {
        $char = mb_chr($point, 'UTF-8');
        expect(Str::trim('a'.$char.'b'))->toBe('a'.$char.'b');
    }
});
