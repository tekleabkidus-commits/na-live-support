<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Files;

use App\Domain\Conversations\Adapters\AdapterRegistry;
use App\Domain\Conversations\Adapters\CarriesFiles;
use App\Domain\Conversations\Adapters\ChannelAdapter;
use App\Domain\Conversations\Adapters\DeliverableKind;
use App\Domain\Conversations\Media\MediaScanner;
use App\Domain\Conversations\Media\MediaStore;
use App\Domain\Conversations\Media\ScanVerdict;
use App\Domain\Modules\ModuleGate;
use App\Models\Conversation;
use App\Models\MessageUpload;
use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Settings\SettingsRepository;
use finfo;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * The door for a file that an agent adds to a reply (Doc 07 FR-18, Doc 04 T-04, SEC-04, ADR 0083).
 *
 * Size, then what the bytes are, then the virus scan, and only then the store and the row. Nothing that was
 * not scanned clean is ever stored, so there is nothing that a later step could send by mistake.
 */
final class ReplyFileIntake
{
    public function __construct(
        private readonly AdapterRegistry $registry,
        private readonly SettingsRepository $settings,
        private readonly MediaScanner $scanner,
        private readonly MediaStore $store,
        private readonly ReplyFiles $files,
        private readonly AuditLogger $audit,
        private readonly ModuleGate $modules,
    ) {}

    /** The largest file that can go to this channel through this installation; 0: no file can be added (the channel, or Doc 16 FR-12). */
    public function maxBytes(string $channel): int
    {
        if (! $this->modules->on('uploads.enabled')) {
            return 0;
        }
        $adapter = in_array($channel, $this->registry->channels(), true) ? $this->registry->adapter($channel) : null;
        if ($adapter === null || $adapter->capabilities()->mediaTypes === []) {
            return 0;
        }

        $mb = $this->settings->get('media.max_mb');

        return (int) min(
            (is_int($mb) ? $mb : throw new RuntimeException('setting media.max_mb must be an int (registered validation).')) * 1024 * 1024,
            $this->scanner->maxBytes() ?? PHP_INT_MAX,
            $adapter instanceof CarriesFiles ? $adapter->maxFileBytes() : PHP_INT_MAX,
            UploadedFile::getMaxFilesize(), // what this web server lets through at all
        );
    }

    /**
     * @return array{0: MessageUpload, 1: bool} the file, and whether this call brought it (a repeat under the same key did not)
     *
     * @throws FileRefused
     */
    public function store(Conversation $conversation, User $user, UploadedFile $file, string $clientKey): array
    {
        $known = $this->files->underKey($conversation, $user, $clientKey);
        if ($known !== null) {
            return [$known->removed_at === null ? $known : throw new FileRefused(FileRefused::REMOVED), false];
        }
        if (count($this->files->waiting($conversation, $user)) >= ReplyFiles::MOST) {
            throw new FileRefused(FileRefused::TOO_MANY);
        }

        $most = $this->maxBytes($conversation->channel);
        if ($most === 0) {
            throw new FileRefused(FileRefused::UNSUPPORTED);
        }
        $adapter = $this->registry->adapter($conversation->channel);
        $bytes = (int) $file->getSize();
        if (in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $bytes > $most) {
            throw new FileRefused(FileRefused::TOO_LARGE);
        }
        $path = (string) $file->getRealPath();
        if (! $file->isValid() || $bytes < 1) {
            throw new FileRefused(FileRefused::UNREADABLE);
        }
        $mime = FileTypes::of((new finfo(FILEINFO_MIME_TYPE))->file($path) ?: null, $file->getClientOriginalName());
        if ($mime === null) {
            throw new FileRefused(FileRefused::UNSUPPORTED);
        }

        $this->scan($path, $conversation, $user);

        [$width, $height] = str_starts_with($mime, 'image/') ? $this->measure($path) : [null, null];
        [$content, $bytes] = $this->content($path, $mime, $bytes);
        $kind = self::kindFor($adapter, $mime, $bytes, $width, $height) ?? throw new FileRefused(FileRefused::UNSUPPORTED);

        $id = (string) Str::uuid7();
        $key = $this->store->store($conversation->identifier(), $id, 0, FileTypes::extension($mime), $content);

        try {
            return [DB::transaction(function () use ($id, $conversation, $user, $clientKey, $key, $kind, $mime, $bytes, $width, $height, $file): MessageUpload {
                $upload = MessageUpload::query()->create([
                    'id' => $id, 'conversation_id' => $conversation->identifier(), 'user_id' => $user->identifier(),
                    'client_key' => $clientKey, 'storage_key' => $key, 'kind' => $kind->value, 'mime' => $mime,
                    'bytes' => $bytes, 'width' => $width, 'height' => $height,
                    'file_name' => FileTypes::name($file->getClientOriginalName(), $mime),
                ]);
                $this->audit->record(
                    actionKey: 'conversation.file_uploaded',
                    entity: 'message_upload',
                    entityId: $id,
                    actorType: AuditActor::Staff,
                    actorId: $user->identifier(),
                    payload: ['conversation_id' => $conversation->identifier(), 'upload_id' => $id, 'mime' => $mime, 'bytes' => $bytes],
                );

                return $upload;
            }), true];
        } catch (Throwable $e) {
            rescue(fn () => $this->store->delete($key), report: false);
            // The same upload twice at one moment (the page gave up on the first): the first one is the file.
            $first = $e instanceof UniqueConstraintViolationException ? $this->files->underKey($conversation, $user, $clientKey) : null;

            return $first !== null ? [$first, false] : throw $e;
        }
    }

    /** As what this channel shows the file; null when it cannot carry it at all (Doc 04 FR-09: capabilities decide). */
    private static function kindFor(ChannelAdapter $adapter, string $mime, int $bytes, ?int $width, ?int $height): ?DeliverableKind
    {
        $best = match (true) {
            $adapter instanceof CarriesFiles => $adapter->kindOfFile($mime, $bytes, $width, $height),
            in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true) => DeliverableKind::Photo,
            in_array($mime, ['video/mp4', 'video/webm'], true) => DeliverableKind::Video,
            in_array($mime, ['audio/mpeg', 'audio/mp4', 'audio/ogg', 'audio/wav'], true) => DeliverableKind::Audio,
            default => DeliverableKind::Document,
        };

        foreach ([$best, DeliverableKind::Document] as $kind) {
            if ($adapter->capabilities()->allowsMediaKind($kind)) {
                return $kind;
            }
        }

        return null;
    }

    private function scan(string $path, Conversation $conversation, User $user): void
    {
        $scan = $this->scanner->scan($this->open($path));
        if ($scan['verdict'] === ScanVerdict::Clean) {
            return;
        }
        if ($scan['verdict'] === ScanVerdict::Unavailable) {
            throw new FileRefused(FileRefused::NOT_CHECKED); // EC-11: never sent unscanned; the agent tries again
        }

        Log::warning('an agent\'s file was refused by the virus scan', ['metric' => 'media.upload_infected', 'conversation_id' => $conversation->identifier()]);
        $this->audit->record(
            actionKey: 'conversation.file_blocked',
            entity: 'conversation',
            entityId: $conversation->identifier(),
            actorType: AuditActor::Staff,
            actorId: $user->identifier(),
            payload: ['conversation_id' => $conversation->identifier(), 'signature' => $scan['signature'] ?? 'unknown'],
        );

        throw new FileRefused(FileRefused::INFECTED);
    }

    /** @return array{0: int, 1: int} */
    private function measure(string $path): array
    {
        $size = @getimagesize($path);
        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            throw new FileRefused(FileRefused::UNREADABLE);
        }

        return [$size[0], $size[1]];
    }

    /**
     * What is stored: the file as it is, and a photo without its hidden details. That is BR-06's rule for a
     * customer's photo; where an agent took one is private too.
     *
     * @return array{0: resource, 1: int}
     */
    private function content(string $path, string $mime, int $bytes): array
    {
        if (! in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            return [$this->open($path), $bytes];
        }

        $photo = PhotoDetails::without((string) file_get_contents($path), $mime) ?? throw new FileRefused(FileRefused::UNREADABLE);
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false || fwrite($stream, $photo) !== strlen($photo)) {
            throw new RuntimeException('no temporary file.');
        }
        rewind($stream);

        return [$stream, strlen($photo)];
    }

    /** @return resource */
    private function open(string $path)
    {
        $stream = fopen($path, 'rb');

        return $stream === false ? throw new FileRefused(FileRefused::UNREADABLE) : $stream;
    }
}
