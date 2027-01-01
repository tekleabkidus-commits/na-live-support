<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Files;

/**
 * Takes the hidden details out of a photo (place, device, time: EXIF, XMP, IPTC) before it leaves, as BR-06
 * does for a customer's photo. The picture itself is not touched: a receipt keeps its sharpness, and a photo
 * of 50 megapixels needs no more memory than its file. How the photo is turned is the one detail that stays.
 */
final class PhotoDetails
{
    /** The photo without its details; null when the bytes are not a whole photo of that type. */
    public static function without(string $bytes, string $type): ?string
    {
        return match ($type) {
            'image/jpeg' => self::jpeg($bytes),
            'image/png' => self::png($bytes),
            'image/webp' => self::webp($bytes),
            default => $bytes,
        };
    }

    private static function jpeg(string $bytes): ?string
    {
        if (! str_starts_with($bytes, "\xFF\xD8")) {
            return null;
        }

        $kept = "\xFF\xD8";
        $at = 2;

        while (true) {
            if (($bytes[$at] ?? '') !== "\xFF" || ! isset($bytes[$at + 1])) {
                return null;
            }
            $marker = ord($bytes[$at + 1]);
            if ($marker === 0xFF) {
                $at++; // a fill byte

                continue;
            }
            if ($marker === 0xD9) {
                return $kept."\xFF\xD9"; // what a phone puts behind the end is another picture, with details of its own
            }
            $length = self::number($bytes, $at + 2, 2);
            $segment = substr($bytes, $at, $length + 2);
            if ($length < 2 || strlen($segment) !== $length + 2) {
                return null;
            }
            if ($marker === 0xE1) { // EXIF and XMP
                $kept .= self::turned(substr($segment, 4));
            } elseif (! in_array($marker, [0xED, 0xFE], true) && ! str_starts_with(substr($segment, 4), "MPF\0")) {
                $kept .= $segment; // without IPTC, comments, and the index of the pictures behind this one
            }
            $at += $length + 2;

            if ($marker === 0xDA) { // the picture itself, up to the next marker
                $next = preg_match('/\xFF[^\x00\xD0-\xD7\xFF]/', $bytes, $found, PREG_OFFSET_CAPTURE, $at) === 1 ? $found[0][1] : null;
                $kept .= $next === null ? substr($bytes, $at) : substr($bytes, $at, $next - $at);
                if ($next === null) {
                    return $kept; // cut off before its end; programs still show it
                }
                $at = $next;
            }
        }
    }

    /** An EXIF block that holds nothing but how the photo is turned; empty when it is upright. */
    private static function turned(string $exif): string
    {
        if (! str_starts_with($exif, "Exif\0\0")) {
            return '';
        }
        $tiff = substr($exif, 6);
        $little = str_starts_with($tiff, 'II');
        $table = self::number($tiff, 4, 4, $little);
        $entries = min(self::number($tiff, $table, 2, $little), 512);

        for ($i = 0; $i < $entries; $i++) {
            $entry = $table + 2 + $i * 12;
            if (self::number($tiff, $entry, 2, $little) === 0x0112) {
                $turn = self::number($tiff, $entry + 8, 2, $little);

                return $turn < 2 || $turn > 8 ? '' : "\xFF\xE1\x00\x22Exif\0\0MM\x00\x2A\x00\x00\x00\x08\x00\x01"
                    ."\x01\x12\x00\x03\x00\x00\x00\x01\x00".chr($turn)."\x00\x00\x00\x00\x00\x00";
            }
        }

        return '';
    }

    private static function png(string $bytes): ?string
    {
        if (! str_starts_with($bytes, "\x89PNG\r\n\x1A\n")) {
            return null;
        }
        $kept = substr($bytes, 0, 8);

        for ($at = 8; isset($bytes[$at + 7]); $at += $length + 12) {
            $length = self::number($bytes, $at, 4);
            $name = substr($bytes, $at + 4, 4);
            $chunk = substr($bytes, $at, $length + 12);
            if (strlen($chunk) !== $length + 12) {
                return null;
            }
            if (! in_array($name, ['eXIf', 'tEXt', 'iTXt', 'zTXt', 'tIME'], true)) {
                $kept .= $chunk;
            }
            if ($name === 'IEND') {
                return $kept;
            }
        }

        return null;
    }

    private static function webp(string $bytes): ?string
    {
        if (! str_starts_with($bytes, 'RIFF') || substr($bytes, 8, 4) !== 'WEBP') {
            return null;
        }
        $kept = '';

        for ($at = 12; isset($bytes[$at + 7]); $at += 8 + $length + $length % 2) {
            $length = self::number($bytes, $at + 4, 4, true);
            $chunk = substr($bytes, $at, 8 + $length + $length % 2);
            if (strlen($chunk) < 8 + $length) {
                return null;
            }
            $name = substr($chunk, 0, 4);
            if ($name === 'VP8X' && isset($chunk[8])) {
                $chunk[8] = chr(ord($chunk[8]) & ~0x0C); // it says that EXIF and XMP follow
            }
            if ($name !== 'EXIF' && $name !== 'XMP ') {
                $kept .= $chunk;
            }
        }

        return $kept === '' ? null : 'RIFF'.pack('V', strlen($kept) + 4).'WEBP'.$kept;
    }

    private static function number(string $bytes, int $at, int $size, bool $little = false): int
    {
        $part = substr($bytes, $at, $size);
        if (strlen($part) !== $size) {
            return 0;
        }

        return (int) hexdec(bin2hex($little ? strrev($part) : $part));
    }
}
