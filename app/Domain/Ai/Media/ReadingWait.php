<?php

declare(strict_types=1);

namespace App\Domain\Ai\Media;

use App\Domain\Ai\Orchestrator\AiOrchestrator;
use App\Domain\Conversations\Inbound\CustomerBurst;
use Illuminate\Support\Facades\DB;

/**
 * Doc 09 §4.2: FR-05 reads the file BEFORE FR-06 classifies the message. A file has to be fetched and scanned first, so
 * the message waits, but only for a file that somebody can read here, and never longer than `ai.media.wait_seconds`
 * (FS-03: then it goes on without the file).
 */
final class ReadingWait
{
    public function __construct(private readonly AiOrchestrator $orchestrator, private readonly CustomerBurst $bursts) {}

    public function isOn(string $messageId): bool
    {
        $readable = [...($this->orchestrator->serves('image') ? ['photo' => 'ocr_ref'] : []), ...($this->orchestrator->serves('audio') ? ['voice' => 'transcript_ref'] : [])];
        if ($readable === []) {
            return false;
        }

        foreach ($this->bursts->messages($messageId) as $message) {
            foreach ((array) json_decode($message->media ?? '[]', true) as $file) {
                $ref = is_array($file) && is_string($file['kind'] ?? null) ? ($readable[$file['kind']] ?? null) : null;
                if ($ref !== null && ($file[$ref] ?? null) === null && in_array($file['scan_status'] ?? 'pending', ['pending', 'scanning', 'clean'], true)) {
                    return $this->isYoung($messageId);
                }
            }
        }

        return false;
    }

    /** Asked of the database's clock (C-11). */
    private function isYoung(string $messageId): bool
    {
        return DB::table('messages')->where('id', $messageId)
            ->whereRaw('created_at > clock_timestamp() - make_interval(secs => ?)', [config()->integer('ai.media.wait_seconds')])->exists();
    }
}
