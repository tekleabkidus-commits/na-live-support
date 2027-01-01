<?php

declare(strict_types=1);

namespace App\Domain\Branding\Checks;

/** Doc 16 FR-04, SEC-02: is a finished email inside the subset that mail programs read, and is nothing in it left open? */
final class EmailSafety
{
    private const TAGS = ['html', 'head', 'meta', 'title', 'body', 'table', 'tbody', 'tr', 'td', 'h1', 'p', 'span', 'a', 'img', 'br', 'b', 'strong', 'i', 'em'];

    public static function problem(string $html): ?string
    {
        preg_match_all('#</?([a-zA-Z][a-zA-Z0-9]*)#', $html, $tags);
        if (($odd = array_diff(array_map(strtolower(...), $tags[1]), self::TAGS)) !== []) {
            return 'tag:'.reset($odd);
        }
        preg_match_all('#\b(?:href|src)="([^"]*)"#i', $html, $targets);
        foreach ($targets[1] as $target) {
            if (preg_match('#^https?://#', html_entity_decode($target)) !== 1) {
                return 'target';
            }
        }
        $text = strip_tags((string) preg_replace('#<(style|head)\b.*?</\1>#is', '', $html));

        // A value nobody filled in: ":ticket" or "{{ticket}}".
        return preg_match('/\{\{\s*\w+\s*\}\}|(?<![\w:\/]):(?:product|link|minutes|days|title|text|report|period|ticket)\b/', $text) === 1 ? 'open_value' : null;
    }
}
