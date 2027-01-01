<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Media;

use App\Domain\Conversations\Inbound\MessageTurnLock;
use App\Domain\Conversations\Outbound\ComposeOutbound;
use App\Domain\Conversations\Realtime\RealtimePusher;
use App\Domain\Conversations\Storage\MessageRepository;
use App\Jobs\Conversations\GenerateThumbnails;
use App\Models\Conversation;
use App\Models\Message;
use App\Support\Events\EventPublisher;
use App\Support\Settings\SettingsRepository;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use League\Flysystem\FilesystemException;
use RuntimeException;

/**
 * FR-10 step 5's chain for ONE media item: fetch (streamed, capped, via the
 * egress proxy) → scan (MediaScanner) → EXIF-strip (BR-06) → store (T-04) →
 * thumbnails (queued) → hooks (T-05). Nothing is ever delivered unscanned: the
 * ONLY path to a storage_key runs through a Clean verdict, and MediaStore
 * refuses signed URLs for anything else (SEC-04).
 *
 * Outcomes by branch:
 *  - EC-02 cap crossed mid-stream → scan_status `rejected`, a media_rejected
 *    SYSTEM marker for staff, and an adapter-delivered customer notice
 *    (messaging.fail.too_large) — terminal, files do not shrink.
 *  - the scanner is away: no answer, at once or after a wait → `scanning`, held (EC-11) and asked
 *    again every minute, until 15 minutes after the first time → `quarantined_pending` + staff
 *    marker. Such an attempt is none of the three. There is no default-allow.
 *  - the scanner is there and could not scan this file → ×3 (NFR-05), then the same end.
 *  - fetch transport failure → retry ×3 (FS-02's "attachment pending"), then
 *    `failed` + staff marker.
 *  - Infected → `infected` + media.infected event; the bytes are NEVER stored,
 *    so SEC-04's "no download path" is an absence, not a guard.
 *  - Clean → strip (photo/sticker), store, `clean` + media.stored, thumbnails
 *    job, and the T-05 hook event for voice (needs_transcript) / photo
 *    (needs_ocr) — Doc 09 subscribes and writes back transcript_ref/ocr_ref.
 *
 * `$now` is a parameter (§8 no-clock rule); attempt bookkeeping lives IN the
 * media item so the EC-11 clock survives worker restarts.
 *
 * AN ATTEMPT IS COUNTED WHEN IT STARTS. One that never ends (the worker died, the database went
 * away) counts too: PendingMediaSweep sends the item in again, and after the third attempt it is
 * `failed` with the staff marker, without another fetch. One worker at a time has an item. A worker that
 * lost its database session lost that lock too: what it writes at the end counts only while its attempt is
 * still the newest one.
 */
final class MediaPipeline
{
    private const MAX_ATTEMPTS = 3;

    /** Two attempts are a minute apart (FetchInboundMedia's delay). A copy that the sweep sent does not make it less. */
    private const ATTEMPTS_APART_SECONDS = 50;

    /** A customer hears "your file was too large" about a message of today, not about an old one. */
    private const NOTICE_WITHIN_HOURS = 24;

    /** Advisory-lock namespace: "mdia" in ASCII; the second key is the message and the item. */
    public const LOCK_NAMESPACE = 0x6D646961;

    public function __construct(
        private readonly MediaFetcher $fetcher,
        private readonly SourceUrlResolvers $resolvers,
        private readonly MediaScanner $scanner,
        private readonly MediaStore $store,
        private readonly MessageRepository $messages,
        private readonly EventPublisher $events,
        private readonly ComposeOutbound $compose,
        private readonly SettingsRepository $settings,
        private readonly RealtimePusher $realtime,
        private readonly int $scanHoldMinutes,
    ) {}

    public function process(Message $message, int $index, CarbonImmutable $now, bool $sentAgain = false): MediaOutcome
    {
        $outcome = MediaOutcome::Done; // another worker has the item right now: nothing to do for this one

        MessageTurnLock::run($message->identifier().':'.$index, function () use ($message, $index, $now, $sentAgain, &$outcome): void {
            $message->refresh(); // it may have changed while this job waited
            $outcome = $this->attempt($message, $index, $now, $sentAgain);
        }, self::LOCK_NAMESPACE);

        return $outcome;
    }

    private function attempt(Message $message, int $index, CarbonImmutable $now, bool $sentAgain): MediaOutcome
    {
        $item = $this->item($message, $index);
        $status = is_string($item['scan_status'] ?? null) ? $item['scan_status'] : 'pending';

        if (! in_array($status, ['pending', 'scanning'], true)) {
            return MediaOutcome::Done; // idempotent on redelivery (C-09)
        }

        if ($sentAgain && $this->messages->mediaAttemptWithin($message, $index, PendingMediaSweep::WAIT_MINUTES * 60)) {
            return MediaOutcome::Done; // it was sent for a file that gave no sign, and this one gave one meanwhile
        }

        if (isset($item['asked_at']) && $this->messages->mediaAttemptWithin($message, $index, self::ATTEMPTS_APART_SECONDS)) {
            return MediaOutcome::Done; // the held file's own next job is on its way, and the sweep looks again
        }

        $conversation = Conversation::query()->findOrFail($message->conversation_id);

        $attempts = (is_int($item['scan_attempts'] ?? null) ? $item['scan_attempts'] : 0) + 1;
        // The attempts that ended only because the scanner was away: EC-11's clock is for them, not the count of three.
        // It starts at the first of them: a file that did not come before that waited for something else.
        $unanswered = is_int($item['scans_unanswered'] ?? null) ? $item['scans_unanswered'] : 0;
        $unansweredSince = is_string($item['unanswered_since'] ?? null)
            ? CarbonImmutable::parse($item['unanswered_since'])
            : $now;

        if ($attempts - $unanswered > self::MAX_ATTEMPTS) {
            // Three attempts started and none of them came to an end.
            $this->settle($message, $index, $conversation, 'failed', $attempts - 1);

            return MediaOutcome::Done;
        }

        if (! $this->messages->updateMediaItem($message, $index, ['scan_attempts' => $attempts, 'asked' => 0], stampedAt: 'attempt_at', ofAttempt: $attempts - 1)) {
            return MediaOutcome::Done; // another worker started one in this moment
        }

        try {
            // A-26: opaque scheme-keyed references resolve PER FETCH ATTEMPT
            // (the first real channel's URLs are short-lived secrets — see
            // SourceUrlResolvers); the resolved URL lives only in this call.
            // Resolver failures classify through the SAME two doors as the
            // fetch itself: MediaTooLarge → terminal reject, RuntimeException
            // → hold/retry (A-26 condition 3).
            $stream = $this->fetcher->fetch(
                $this->resolvers->resolve(is_string($item['source_url'] ?? null) ? $item['source_url'] : ''),
                $this->capBytes(),
            );
        } catch (MediaTooLarge) {
            $this->reject($message, $index, $conversation, $attempts, $now);

            return MediaOutcome::Done;
        } catch (RuntimeException) {
            return $this->holdOrEnd($message, $index, $conversation, $attempts, $attempts - $unanswered, 'failed');
        }

        $scan = $this->scanner->scan($stream);

        if ($scan['verdict'] === ScanVerdict::Unavailable) {
            if ($scan['of_this_file'] ?? false) {
                return $this->holdOrEnd($message, $index, $conversation, $attempts, $attempts - $unanswered, 'quarantined_pending');
            }

            if ($unansweredSince->diffInMinutes($now, true) >= $this->scanHoldMinutes) {
                $this->settle($message, $index, $conversation, 'quarantined_pending', $attempts);

                return MediaOutcome::Done;
            }

            return $this->hold($message, $index, $attempts, [
                'scans_unanswered' => $unanswered + 1,
                'unanswered_since' => $unansweredSince->toIso8601String(),
            ]);
        }

        if ($scan['verdict'] === ScanVerdict::Infected) {
            DB::transaction(function () use ($message, $index, $conversation, $scan, $attempts): void {
                if (! $this->messages->updateMediaItem($message, $index, [
                    'scan_status' => 'infected',
                    'scan_signature' => $scan['signature'],
                ], ofAttempt: $attempts)) {
                    return;
                }

                $this->events->publish('media.infected', [
                    'tenant_id' => $message->getAttribute('tenant_id'),
                    'message_id' => $message->identifier(),
                    'conversation_id' => $conversation->identifier(),
                    'index' => $index,
                    'signature' => $scan['signature'] ?? 'unknown',
                ]);
            });

            return MediaOutcome::Done;
        }

        // Clean: strip metadata where BR-06 demands it, then store, then hooks.
        $kind = is_string($item['kind'] ?? null) ? $item['kind'] : 'document';

        if (in_array($kind, ['photo', 'sticker'], true)) {
            $stream = $this->stripExif($stream, is_string($item['mime'] ?? null) ? $item['mime'] : 'image/jpeg');
        }

        rewind($stream);

        try {
            $storageKey = $this->store->store(
                $conversation->identifier(),
                $message->identifier(),
                $index,
                $this->extensionFor($item),
                $stream,
            );
        } catch (FilesystemException) {
            // FS-02: object storage down. Same posture as a fetch-transport
            // failure — held "attachment pending" with redispatch (retry with
            // backoff), ×3 then terminal `failed` + staff marker; text was
            // never touched (it doesn't pass through here). Found by the step
            // 9c drill: this throw previously killed the tries=1 job with the
            // item stuck in `pending` and no retry at all. Alert routing is
            // Doc 18's (bucket).
            return $this->holdOrEnd($message, $index, $conversation, $attempts, $attempts - $unanswered, 'failed');
        }

        $brought = DB::transaction(function () use ($message, $index, $conversation, $storageKey, $kind, $attempts): bool {
            if (! $this->messages->updateMediaItem($message, $index, [
                'scan_status' => 'clean',
                'storage_key' => $storageKey,
            ], ofAttempt: $attempts)) {
                return false;
            }

            $base = [
                'tenant_id' => $message->getAttribute('tenant_id'),
                'message_id' => $message->identifier(),
                'conversation_id' => $conversation->identifier(),
                'index' => $index,
            ];

            $this->events->publish('media.stored', $base);

            // T-05: hooks only — provider-agnostic, Doc 09 subscribes.
            if ($kind === 'voice') {
                $this->events->publish('media.needs_transcript', $base + ['storage_key' => $storageKey]);
            }

            if ($kind === 'photo') {
                $this->events->publish('media.needs_ocr', $base + ['storage_key' => $storageKey]);
            }

            return true;
        });

        if ($brought && in_array($kind, ['photo', 'sticker'], true)) {
            GenerateThumbnails::dispatch($message->identifier(), $index)->onQueue('media');
        }

        return MediaOutcome::Done;
    }

    /** EC-02: terminal rejection + staff marker + adapter-delivered customer notice. */
    private function reject(Message $message, int $index, Conversation $conversation, int $attempts, CarbonImmutable $now): void
    {
        $rejected = $this->settle($message, $index, $conversation, 'rejected', $attempts);

        if (! $rejected || $message->deleted_at !== null || $message->created_at?->lt($now->subHours(self::NOTICE_WITHIN_HOURS))) {
            return;
        }

        // The customer's half rides the ordinary outbound path (fake adapter's
        // template this session; Docs 05/13 re-prove per channel — bucket).
        // Locale: tenant-default fallback chain (C-08); per-customer language
        // arrives with Doc 08's profile.
        $this->compose->compose(
            $conversation,
            'system',
            null,
            'text',
            __('messaging.fail.too_large', ['max_mb' => intdiv($this->capBytes(), 1024 * 1024)]),
        );
    }

    /** The file did not come, could not be scanned or could not be stored: three tries, a minute apart (NFR-05, FS-02). */
    private function holdOrEnd(
        Message $message,
        int $index,
        Conversation $conversation,
        int $attempts,
        int $tries,
        string $terminalStatus,
    ): MediaOutcome {
        if ($tries >= self::MAX_ATTEMPTS) {
            $this->settle($message, $index, $conversation, $terminalStatus, $attempts);

            return MediaOutcome::Done;
        }

        return $this->hold($message, $index, $attempts);
    }

    /** @param array<string, int|string> $noted */
    private function hold(Message $message, int $index, int $attempts, array $noted = []): MediaOutcome
    {
        $held = $this->messages->updateMediaItem($message, $index, ['scan_status' => 'scanning'] + $noted, ofAttempt: $attempts);

        return $held ? MediaOutcome::Held : MediaOutcome::Done;
    }

    /** The honest end of an item that could not be brought in, with EC-11's staff notice in the thread. */
    private function settle(Message $message, int $index, Conversation $conversation, string $terminalStatus, int $attempts): bool
    {
        $settled = DB::transaction(function () use ($message, $index, $conversation, $terminalStatus, $attempts): bool {
            if (! $this->messages->updateMediaItem($message, $index, ['scan_status' => $terminalStatus], ofAttempt: $attempts)) {
                return false;
            }

            $this->messages->persistSystemMarker($conversation, 'media_'.$terminalStatus, [
                'message_id' => $message->identifier(),
                'index' => $index,
            ]);

            return true;
        });

        if ($settled) {
            // The staff who have the conversation open see the end at once: ids only, as for an arriving message.
            $this->realtime->toConversation($conversation->identifier(), 'media.'.$terminalStatus, [
                'conversation_id' => $conversation->identifier(),
                'message_id' => $message->identifier(),
            ]);
        }

        return $settled;
    }

    /**
     * @param  resource  $stream
     * @return resource re-encoded via GD, which never carries EXIF through (BR-06)
     */
    private function stripExif($stream, string $mime)
    {
        rewind($stream);
        $contents = stream_get_contents($stream);

        if ($contents === false) {
            throw new RuntimeException('could not read the fetched media stream for EXIF stripping.');
        }

        $encoded = (new ImageManager(new Driver))->decodeBinary($contents)->encodeUsingMediaType($mime);

        $stream = $encoded->toStream();

        if (! is_resource($stream)) {
            throw new RuntimeException('re-encode produced no stream.');
        }

        return $stream;
    }

    private function capBytes(): int
    {
        $maxMb = $this->settings->get('media.max_mb');

        if (! is_int($maxMb) || $maxMb < 1) {
            throw new RuntimeException('setting media.max_mb must be a positive int (registered validation).');
        }

        // A file the scanner cannot take could only be held for ever; refusing it tells the
        // customer why (EC-02, ADR 0031).
        return min($maxMb * 1024 * 1024, $this->scanner->maxBytes() ?? PHP_INT_MAX);
    }

    /** @return array<string, mixed> */
    private function item(Message $message, int $index): array
    {
        $item = $message->media[$index] ?? null;

        if (! is_array($item)) {
            throw new DomainException(sprintf('message %s has no media item %d.', $message->identifier(), $index));
        }

        return $item;
    }

    /** @param array<string, mixed> $item */
    private function extensionFor(array $item): string
    {
        $mime = is_string($item['mime'] ?? null) ? $item['mime'] : 'application/octet-stream';

        return match ($mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'audio/ogg' => 'ogg',
            'audio/mpeg' => 'mp3',
            'audio/webm' => 'weba',
            'audio/mp4' => 'm4a',
            'video/mp4' => 'mp4',
            'application/pdf' => 'pdf',
            default => 'bin',
        };
    }
}
