<?php

declare(strict_types=1);

namespace App\Domain\Telegram\Outbound;

/**
 * FR-16: text > max_text splits at WORD BOUNDARIES into sequential parts,
 * each annotated "part i/n". The lane sends the parts in order (Doc 04 FR-15
 * lanes); EC-09 — a mid-split failure holds the lane and retry RESUMES from
 * the failed part, never from part 1 (sabotage #15 pins this).
 *
 * Pure and deterministic: given text + limit it yields the same parts, so a
 * resume recomputes the exact segment list and picks up at the failed index.
 */
final class MessageSplitter
{
    /** Room for the blank line and the longest annotation in either language. */
    private const ANNOTATION_MARGIN = 24;

    /**
     * @return list<array{index: int, total: int, text: string}> one entry per part
     */
    public static function split(string $text, int $limit, string $language = 'en'): array
    {
        if (self::length($text) <= $limit) {
            return [['index' => 1, 'total' => 1, 'text' => $text]];
        }

        $segments = self::segment($text, max(1, $limit - self::ANNOTATION_MARGIN));
        $total = count($segments);

        $parts = [];
        foreach ($segments as $i => $segment) {
            $index = $i + 1;
            $label = __('messaging.split.part', ['index' => $index, 'total' => $total], $language);
            $parts[] = [
                'index' => $index,
                'total' => $total,
                'text' => $segment."\n\n".(is_string($label) ? $label : $index.'/'.$total),
            ];
        }

        return $parts;
    }

    /**
     * Length in UTF-16 units, which is how Telegram measures text: an emoji counts as two.
     * Counting characters instead would let an emoji-heavy part through and fail at Telegram.
     */
    private static function length(string $text): int
    {
        return intdiv(strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }

    /**
     * Greedy word-boundary packing; a single word longer than the budget is
     * hard-split (never dropped).
     *
     * @return list<string>
     */
    private static function segment(string $text, int $budget): array
    {
        $segments = [];
        $current = '';
        $flush = static function () use (&$segments, &$current): void {
            if (trim($current) !== '') {
                $segments[] = rtrim($current);
            }
            $current = '';
        };

        foreach (preg_split('/(\s+)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text] as $token) {
            if (self::length($token) > $budget) {
                // A single oversize word: flush, then hard-cut it, character by character.
                $flush();
                foreach (mb_str_split($token) as $character) {
                    if (self::length($current.$character) > $budget) {
                        $flush();
                    }
                    $current .= $character;
                }

                continue;
            }

            if (self::length($current) + self::length($token) > $budget) {
                $flush();
                $token = ltrim($token);
            }
            $current .= $token;
        }

        $flush();

        return $segments;
    }
}
