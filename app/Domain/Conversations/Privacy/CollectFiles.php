<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Privacy;

use App\Domain\Privacy\SubjectExport\Subject;
use App\Domain\Privacy\SubjectExport\SubjectCollector;

/**
 * The list of files. The files are not in the package and neither are links to them: a link is
 * made at the moment somebody downloads (SubjectExports::files) and lives for a quarter of an hour.
 */
final class CollectFiles implements SubjectCollector
{
    public function section(): string
    {
        return 'files';
    }

    public function file(): string
    {
        return 'files-manifest.json';
    }

    public function columns(): array
    {
        return ['name', 'at', 'conversation', 'from', 'kind', 'bytes'];
    }

    public function rows(Subject $subject): iterable
    {
        foreach (self::all($subject) as $file) {
            unset($file['key']);
            yield $file;
        }
    }

    /** @return iterable<array{name: string, at: string, conversation: int, from: string, kind: string, mime: string|null, bytes: int|null, status: string, key: string|null}> */
    public static function all(Subject $subject): iterable
    {
        $number = 0;
        foreach (SharedMessages::of($subject) as $message) {
            foreach ((array) json_decode($message->media, true) as $item) {
                $item = is_array($item) ? $item : [];
                $mime = is_string($item['mime'] ?? null) ? $item['mime'] : null;
                $clean = ($item['scan_status'] ?? null) === 'clean' && is_string($item['storage_key'] ?? null);
                yield [
                    'name' => SharedMessages::fileName(++$number, $mime), 'at' => $message->at, 'conversation' => $message->conversation, 'from' => $message->author_type,
                    'kind' => is_string($item['kind'] ?? null) ? $item['kind'] : 'file', 'mime' => $mime, 'bytes' => is_int($item['bytes'] ?? null) ? $item['bytes'] : null,
                    // A file that the virus scan stopped is named and never handed out (Doc 04 SEC-04).
                    'status' => $clean ? 'available' : 'not_available', 'key' => $clean ? $item['storage_key'] : null,
                ];
            }
        }
    }
}
