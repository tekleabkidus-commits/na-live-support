<?php

declare(strict_types=1);

namespace App\Domain\Webchat\Media;

/**
 * Doc 13 FR-16 / Doc 04 FR-05 — is this file a sound, and of which type?
 *
 * Browsers record a voice note into a container that can also hold a picture: Chrome into WebM, Safari into
 * MP4. The usual look at the first bytes calls both a video. This one reads which tracks the file names: with
 * sound and no picture it is a sound. Ogg (Firefox) says so itself. A file that cannot be read this way keeps
 * the type it had.
 */
final class SoundFile
{
    /** The type each sound is kept under => the extension of its stored name. */
    public const EXTENSIONS = [
        'audio/webm' => 'weba', 'audio/ogg' => 'ogg', 'audio/mp4' => 'm4a', 'audio/mpeg' => 'mp3',
        'audio/wav' => 'wav', 'audio/aac' => 'aac', 'audio/flac' => 'flac',
    ];

    /** Other names of the same types, as the system's detector gives them. */
    private const ALIASES = [
        'audio/x-m4a' => 'audio/mp4', 'audio/x-wav' => 'audio/wav', 'audio/x-aac' => 'audio/aac',
        'audio/x-hx-aac-adts' => 'audio/aac', 'audio/x-flac' => 'audio/flac',
    ];

    /** The tracks are named at the start of a recording; an MP4 that names them at its end is found through its boxes. */
    private const HEAD_BYTES = 65536;

    private const MAX_INDEX_BYTES = 1048576;

    /** A recording has a handful of boxes before its index; a file of endless empty ones must not keep a worker busy. */
    private const MAX_BOXES = 256;

    private const EBML = "\x1A\x45\xDF\xA3";

    /** Where a WebM names its tracks: Segment > Tracks > TrackEntry. */
    private const WEBM_PATH = [0x18538067, 0x1654AE6B, 0xAE];

    private const WEBM_TRACK_TYPE = 0x83; // 1 = picture, 2 = sound

    private const WEBM_CLUSTER = 0x1F43B675; // the sound itself begins: no track is named after it

    public static function typeOf(string $path, string $detected): string
    {
        $file = fopen($path, 'rb');
        if ($file === false) {
            return $detected;
        }
        try {
            $head = (string) fread($file, self::HEAD_BYTES);
            $sound = match (true) {
                str_starts_with($head, self::EBML) => self::webmIsSound($head) ? 'audio/webm' : null,
                substr($head, 4, 4) === 'ftyp' => self::mp4IsSound($file) ? 'audio/mp4' : null,
                default => null,
            };
        } finally {
            fclose($file);
        }

        return $sound ?? self::ALIASES[$detected] ?? $detected;
    }

    /** The type behind an extension of ours; null for everything that is not a sound. */
    public static function typeForName(string $name): ?string
    {
        $type = array_search(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::EXTENSIONS, true);

        return $type === false ? null : $type;
    }

    private static function webmIsSound(string $head): bool
    {
        $types = self::webmTrackTypes($head, 0, strlen($head), 0);

        return $types !== [] && array_unique($types) === [2] && str_contains(substr($head, 0, 64), 'webm');
    }

    /**
     * EBML: an element is an id, a length and its content.
     *
     * @return list<int>
     */
    private static function webmTrackTypes(string $bytes, int $at, int $end, int $depth): array
    {
        $types = [];
        while ($at < $end) {
            $id = self::vint($bytes, $at, false);
            $length = $id === null ? null : self::vint($bytes, $at + $id[1], true);
            if ($id === null || $length === null) {
                break;
            }
            $start = $at + $id[1] + $length[1];
            // A live recording does not know its own length yet: it says "unknown" and goes to the end.
            $unknown = $length[0] === (1 << (7 * $length[1])) - 1;
            $stop = $unknown ? $end : min($end, $start + $length[0]);
            if ($id[0] === self::WEBM_CLUSTER) {
                break;
            }
            if ($id[0] === (self::WEBM_PATH[$depth] ?? null)) {
                array_push($types, ...self::webmTrackTypes($bytes, $start, $stop, $depth + 1));
            } elseif ($depth === count(self::WEBM_PATH) && $id[0] === self::WEBM_TRACK_TYPE && $stop > $start) {
                $types[] = ord($bytes[$stop - 1]);
            }
            $at = $stop;
        }

        return $types;
    }

    /** @return array{0: int, 1: int}|null the number and how many bytes it took */
    private static function vint(string $bytes, int $at, bool $withoutMarker): ?array
    {
        $first = isset($bytes[$at]) ? ord($bytes[$at]) : 0;
        $size = 1;
        while ($size <= 8 && ($first & (0x80 >> ($size - 1))) === 0) {
            $size++;
        }
        if ($first === 0 || $at + $size > strlen($bytes)) {
            return null;
        }
        $value = $withoutMarker ? $first & (0xFF >> $size) : $first;
        for ($i = 1; $i < $size; $i++) {
            $value = ($value << 8) | ord($bytes[$at + $i]);
        }

        return [$value, $size];
    }

    /**
     * MP4: boxes of a length and a name. `moov` holds one `hdlr` for each track, which says "soun" or "vide".
     *
     * @param  resource  $file
     */
    private static function mp4IsSound($file): bool
    {
        $at = 0;
        for ($box = 0; $box < self::MAX_BOXES && fseek($file, $at) === 0 && strlen($header = (string) fread($file, 8)) === 8; $box++) {
            /** @var array{1: int} $size */
            $size = unpack('N', $header);
            if (substr($header, 4) === 'moov') {
                $index = (string) fread($file, max(1, min($size[1], self::MAX_INDEX_BYTES)));
                preg_match_all('/hdlr.{8}(soun|vide)/s', $index, $found);

                return in_array('soun', $found[1], true) && ! in_array('vide', $found[1], true);
            }
            if ($size[1] < 8) {
                return false; // the last box, or one of more than 4 GB: not a recording
            }
            $at += $size[1];
        }

        return false;
    }
}
