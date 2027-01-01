<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Privacy;

use App\Domain\Privacy\SubjectExport\Subject;
use App\Domain\Privacy\SubjectExport\SubjectCollector;

final class CollectMessages implements SubjectCollector
{
    public function section(): string
    {
        return 'messages';
    }

    public function file(): string
    {
        return 'messages.json';
    }

    public function columns(): array
    {
        return ['at', 'conversation', 'from', 'text', 'files'];
    }

    public function rows(Subject $subject): iterable
    {
        $file = 0;
        foreach (SharedMessages::of($subject) as $message) {
            $files = [];
            foreach ((array) json_decode($message->media, true) as $item) {
                $files[] = SharedMessages::fileName(++$file, is_array($item) ? $item['mime'] ?? null : null);
            }
            yield [
                'at' => $message->at, 'conversation' => $message->conversation, 'channel' => $message->channel, 'from' => $message->author_type,
                'text' => $message->body, 'files' => $files, 'edited' => $message->edited, 'deleted' => $message->deleted,
            ];
        }
    }
}
