<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Files;

/**
 * Which files an agent may send, decided from the bytes and never from the name (Doc 04 SEC-01).
 *
 * A closed list: programs, scripts, web pages and SVG are not on it. Office files are containers, so for
 * them alone the name says which kind of container it is; the bytes still have to be that container.
 */
final class FileTypes
{
    /** The real type of the bytes => the endings it may carry; the first one is given when the name has another. */
    private const TYPES = [
        'image/jpeg' => ['jpg', 'jpeg'],
        'image/png' => ['png'],
        'image/webp' => ['webp'],
        'image/gif' => ['gif'],
        'image/heic' => ['heic'],
        'image/heif' => ['heif', 'heic'],
        'video/mp4' => ['mp4', 'm4v'],
        'video/quicktime' => ['mov'],
        'video/webm' => ['webm'],
        'audio/ogg' => ['ogg', 'oga', 'opus'],
        'audio/mpeg' => ['mp3'],
        'audio/mp4' => ['m4a'],
        'audio/wav' => ['wav'],
        'application/pdf' => ['pdf'],
        'text/plain' => ['txt', 'csv', 'log', 'md'],
        'text/csv' => ['csv'],
        'application/msword' => ['doc'],
        'application/vnd.ms-excel' => ['xls'],
        'application/vnd.ms-powerpoint' => ['ppt'],
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => ['docx'],
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => ['xlsx'],
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => ['pptx'],
        'application/zip' => ['zip'],
    ];

    /** Other names the same bytes go by. */
    private const SAME_AS = [
        'audio/x-m4a' => 'audio/mp4',
        'audio/x-wav' => 'audio/wav',
        'audio/vnd.wave' => 'audio/wav',
        'application/ogg' => 'audio/ogg',
        'application/csv' => 'text/csv',
        'video/x-m4v' => 'video/mp4',
        'application/x-zip-compressed' => 'application/zip',
    ];

    /** The two office containers => what the ending of the name makes of them. */
    private const CONTAINERS = [
        'application/zip' => ['docx', 'xlsx', 'pptx'],
        'application/x-ole-storage' => ['doc', 'xls', 'ppt'],
        'application/CDFV2' => ['doc', 'xls', 'ppt'],
        'application/vnd.ms-office' => ['doc', 'xls', 'ppt'],
    ];

    private const NAME_LENGTH = 120;

    /** The type of a file an agent may send, or null when it may not be sent. */
    public static function of(?string $sniffed, string $name): ?string
    {
        $type = self::SAME_AS[$sniffed ?? ''] ?? $sniffed ?? '';
        $ending = self::ending($name);

        if (in_array($ending, self::CONTAINERS[$type] ?? [], true)) {
            foreach (self::TYPES as $known => $endings) {
                if ($endings === [$ending]) {
                    return $known;
                }
            }
        }

        return isset(self::TYPES[$type]) ? $type : null;
    }

    /** The name the customer gets: no path, no control or direction characters, and an ending that fits the bytes. */
    public static function name(string $given, string $type): string
    {
        $name = basename(str_replace('\\', '/', $given));
        $name = trim((string) preg_replace('/[\p{C}\/:*?"<>|]+/u', '', mb_scrub($name, 'UTF-8')), " .\t");
        $endings = self::TYPES[$type] ?? ['bin'];
        $ending = self::ending($name);
        $fits = in_array($ending, $endings, true);
        $stem = $fits ? mb_substr($name, 0, -1 - strlen($ending)) : $name;
        $stem = trim(mb_substr($stem, 0, self::NAME_LENGTH));

        return ($stem === '' ? 'file' : $stem).'.'.($fits ? $ending : $endings[0]);
    }

    public static function extension(string $type): string
    {
        return self::TYPES[$type][0] ?? 'bin';
    }

    /** @return list<string> the endings for a file picker, with the dot */
    public static function endings(): array
    {
        return array_map(static fn (string $ending): string => '.'.$ending, array_values(array_unique(array_merge(...array_values(self::TYPES)))));
    }

    private static function ending(string $name): string
    {
        return preg_match('/\.([A-Za-z0-9]{1,8})$/', $name, $found) === 1 ? strtolower($found[1]) : '';
    }
}
