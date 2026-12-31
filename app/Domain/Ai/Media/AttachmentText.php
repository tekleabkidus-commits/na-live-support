<?php

declare(strict_types=1);

namespace App\Domain\Ai\Media;

use App\Domain\Ai\Prompt\InstructionStripper;
use App\Domain\Ai\Prompt\PiiRedaction;

/**
 * A customer's message as words for a model: what was typed, and one line for each file (Doc 09 FR-05, FR-19b, N-07).
 *
 * The line says which kind of file it is, what was read from it and that this is the customer's claim. For a file that
 * nobody has read it says exactly that, so that a model never has to guess, and never may.
 */
final class AttachmentText
{
    private const NAMES = ['photo' => 'photo', 'voice' => 'voice message', 'audio' => 'sound file', 'video' => 'video', 'document' => 'document'];

    /** The typed words and the lines of the files. '' for a message with neither, and for one the customer took back. */
    public static function of(object $row): string
    {
        $row = self::kept($row);

        return implode("\n", array_filter([self::typed($row), ...array_map(self::line(...), self::files($row))], static fn (string $line): bool => $line !== ''));
    }

    /** Is there a file of which nobody knows the content? */
    public static function hasUnread(object $row): bool
    {
        return array_filter(self::files(self::kept($row)), static fn (array $file): bool => self::name($file) !== null && self::reading($file) === null) !== [];
    }

    /** Is there anything that an answer could be about: typed words, a receipt that was read, a voice that was written down? */
    public static function saysSomething(object $row): bool
    {
        $row = self::kept($row);

        return self::typed($row) !== ''
            || array_filter(self::files($row), static fn (array $file): bool => self::reading($file) !== null) !== [];
    }

    /** The words to look up articles with: no platform sentences, no amounts. */
    public static function toSearch(object $row): string
    {
        $row = self::kept($row);
        $words = [self::typed($row)];
        foreach (self::files($row) as $file) {
            $reading = self::reading($file);
            if ($reading !== null) {
                $words[] = is_string($reading['text'] ?? null) ? $reading['text'] : 'receipt payment '.self::field($reading, 'method');
            }
        }

        return trim(implode(' ', $words));
    }

    /**
     * What the handoff packet carries for the person who takes over (EC-03).
     *
     * @return list<array<string, mixed>>
     */
    public static function forPacket(object $row): array
    {
        $row = self::kept($row);
        $entries = [];
        foreach (self::files($row) as $index => $file) {
            if (self::name($file) === null) {
                continue;
            }
            $reading = self::reading($file);
            $entries[] = ['message_id' => $row['id'] ?? null, 'index' => $index, 'kind' => $file['kind'], 'read' => $reading !== null, 'verified' => false]
                + (is_array($reading['fields'] ?? null) ? ['fields' => $reading['fields']] : [])
                + (is_string($reading['text'] ?? null) ? ['text' => $reading['text']] : []);
        }

        return $entries;
    }

    /** One line of plain words: no control characters, no marks that our own prompts use as a fence. */
    public static function plain(string $text, int $length): string
    {
        $text = (string) preg_replace(['/<{2,}|>{2,}/', '/[\p{Cc}\p{Cf}\s]+/u'], ' ', mb_scrub($text));

        return trim(mb_substr(trim($text), 0, $length));
    }

    /** @param array<string, mixed> $file */
    private static function name(array $file): ?string
    {
        return is_string($file['kind'] ?? null) ? (self::NAMES[$file['kind']] ?? null) : null;
    }

    /** @param array<string, mixed> $file */
    private static function line(array $file): string
    {
        if (($file['kind'] ?? null) === 'sticker') {
            return '[The customer sent a sticker.]';
        }
        $name = self::name($file) ?? 'file';
        $reading = self::reading($file);
        if ($reading === null) {
            return "[The customer sent a {$name}. Nobody has read it: you do not know what is in it. Say so, or hand over. Never guess an amount, a date, a reference or anything else about it.]";
        }
        if (is_string($reading['text'] ?? null)) {
            $said = (new PiiRedaction)->mask((new InstructionStripper)->strip($reading['text'])['content'])['text'];

            return "[The customer sent a {$name}. A machine wrote it down, so words can be wrong. The customer says:] {$said}";
        }

        $shown = [];
        foreach (ReceiptFields::NAMES as $field) {
            $value = self::field($reading, $field);
            if ($value !== '') {
                $entry = is_array($reading['fields'] ?? null) ? $reading['fields'][$field] : [];
                $shown[] = $field.' '.$value.(is_array($entry) && ($entry['confidence'] ?? 0) < ReceiptFields::CLEAR_FROM ? ' (hard to read)' : '');
            }
        }

        return '[The customer sent a photo of a receipt. A machine read on it: '.implode('; ', $shown).'. This is only what the photo claims. It can be wrong or changed, and nobody has checked that money moved: say "your receipt shows", never that a payment arrived.]';
    }

    /**
     * What was read, or null when nobody knows the content. A photo that is no receipt was not described, so it counts as unknown.
     *
     * @param  array<string, mixed>  $file
     * @return array<string, mixed>|null
     */
    private static function reading(array $file): ?array
    {
        $ref = ($file['kind'] ?? null) === 'photo' ? ($file['ocr_ref'] ?? null) : ($file['transcript_ref'] ?? null);
        if (! is_array($ref) || ($ref['status'] ?? 'read') !== 'read') {
            return null;
        }
        $told = is_string($ref['text'] ?? null) && $ref['text'] !== '' || is_array($ref['fields'] ?? null) && $ref['fields'] !== [];

        /** @var array<string, mixed> $ref */
        return $told ? $ref : null;
    }

    /** @param array<string, mixed> $reading */
    private static function field(array $reading, string $name): string
    {
        $entry = is_array($reading['fields'] ?? null) ? ($reading['fields'][$name] ?? null) : null;

        return is_array($entry) && is_scalar($entry['value'] ?? null) ? self::plain((string) $entry['value'], 60) : '';
    }

    /** @return array<array-key, mixed> the row, or nothing when the customer took the message back */
    private static function kept(object $row): array
    {
        $row = (array) $row;

        return ($row['deleted_at'] ?? null) === null ? $row : [];
    }

    /** @param array<array-key, mixed> $row */
    private static function typed(array $row): string
    {
        return is_string($row['body'] ?? null) ? trim($row['body']) : '';
    }

    /**
     * @param  array<array-key, mixed>  $row
     * @return list<array<string, mixed>> only a customer's files: staff and the platform know what they sent
     */
    private static function files(array $row): array
    {
        if (($row['author_type'] ?? 'customer') !== 'customer') {
            return [];
        }
        $media = is_string($row['media'] ?? null) ? json_decode($row['media'], true) : ($row['media'] ?? null);

        /** @var list<array<string, mixed>> */
        return is_array($media) ? array_values(array_filter($media, 'is_array')) : [];
    }
}
