<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Storage;

use App\Domain\Conversations\Adapters\NormalizedInbound;
use App\Domain\Conversations\Messages\LanguageDetector;
use App\Models\Conversation;
use App\Models\Message;
use App\Support\Http\CursorPage;
use App\Support\Http\CursorPagination;
use Illuminate\Support\Facades\DB;

/**
 * The ONLY path to the partitioned messages table (Doc 04 T-01, Doc 01 R-05: no
 * ad-hoc Eloquent on partitions — a structural test greps for strays).
 *
 * Ordering truth lives here: thread pages are (created_at, id) — receipt time plus
 * UUIDv7 tiebreak (FR-07/BR-04, C-11). Channel timestamps land in
 * channel_occurred_at, metadata only.
 */
final class MessageRepository
{
    /** One row's text, in BYTES — the table's own limit (messages_body_size_check). */
    public const MAX_BODY_BYTES = 16384;

    /**
     * Persist one normalized inbound message (FR-10 step 4's row half — the caller
     * owns the transaction that also writes the outbox event). Media items become
     * PLACEHOLDERS (scan_status pending) for the media jobs (step 5).
     */
    public function persistInbound(
        Conversation $conversation,
        NormalizedInbound $inbound,
        string $customerId,
        bool $quarantined = false,
        ?\App\Domain\Conversations\Inbound\InboundAuthor $author = null,
    ): Message {
        return Message::query()->create([
            'conversation_id' => $conversation->identifier(),
            'direction' => 'in',
            // A-27: an inbound is the CUSTOMER's unless a channel resolver
            // proved otherwise server-side (owner-phone, T-03). The default
            // is unchanged, so non-owner inbound is byte-identical.
            'author_type' => $author !== null ? $author->authorType : 'customer',
            'author_id' => $author !== null ? $author->authorId : $customerId,
            'kind' => $inbound->kind->value,
            'body' => $inbound->body,
            'media' => array_map(
                static fn ($item): array => [
                    'kind' => $item->kind->value,
                    'source_url' => $item->sourceUrl,
                    'mime' => $item->mime,
                    'bytes' => $item->bytes,
                    'width' => $item->width,
                    'height' => $item->height,
                    'duration_seconds' => $item->durationSeconds,
                    'storage_key' => null,
                    'thumb_key' => null,
                    'transcript_ref' => null,
                    'ocr_ref' => null,
                    // §13: the stored alt slot every image needs, staff-editable
                    // (setMediaAltText) and reusable by the KB. The slot and its
                    // writer are Doc 04's; the editing SURFACE is Doc 07's.
                    'alt_text' => null,
                    'scan_status' => 'pending',
                ],
                $inbound->media,
            ),
            // §14: detected language, stored per message and exposed. Nullable —
            // no consumer may assume it is populated (see LanguageDetector).
            'language' => app(LanguageDetector::class)->detect($inbound->body),
            'external_message_id' => $inbound->externalMessageId,
            'quarantined' => $quarantined,
            // A-27/EC-05: when a resolver claimed authorship, SNAPSHOT the
            // reported type and the display-as-of-now, so historical
            // attribution keeps the old display even as the identity renames
            // forward.
            'channel_meta' => $author === null ? $inbound->channelMeta : ($inbound->channelMeta + [
                'reported_agent_type' => $author->reportedAgentType,
                'owner_phone_display' => $author->display,
            ]),
            'channel_occurred_at' => $inbound->occurredAt,
        ]);
    }

    /**
     * Persist one outbound message in `queued` (FR-12) — every compose source (agent,
     * AI, automation, system) starts here; the outbox job is the caller's half of the
     * same transaction.
     *
     * COUNTERSIGNED CORE EDIT (S09 step 10 packet, additive, default-preserving):
     * `$channelMeta` lands in channel_meta AT INSERT — the one write of that column
     * for an outbound row. First consumer: Doc 09 FR-15's ai_translation (the
     * agent's original beside the sent translation, for the hover). The absent-param
     * path is byte-identical to the prior behavior (proven by TranslateSendTest).
     *
     * `$file` is a file that was scanned before it was stored (ADR 0083): its item is `clean` from the start.
     *
     * @param  array<string, mixed>  $channelMeta
     */
    public function persistOutbound(
        Conversation $conversation,
        string $authorType,
        ?string $authorId,
        string $kind,
        ?string $body,
        ?string $idempotencyKey = null,
        array $channelMeta = [],
        ?\App\Models\MessageUpload $file = null,
    ): Message {
        // An empty $channelMeta leaves the column to its DB default ('{}') — the
        // absent-param row is byte-identical to the pre-edit row (json [] ≠ {}).
        $media = $file === null ? [] : ['media' => [[
            'kind' => $file->kind,
            'mime' => $file->mime,
            'bytes' => $file->bytes,
            'width' => $file->width,
            'height' => $file->height,
            'duration_seconds' => null,
            'name' => $file->file_name,
            'upload_id' => $file->identifier(),
            'storage_key' => $file->storage_key,
            'thumb_key' => null,
            'transcript_ref' => null,
            'ocr_ref' => null,
            'alt_text' => null,
            'scan_status' => 'clean',
        ]]];

        return Message::query()->create(($channelMeta === [] ? [] : ['channel_meta' => $channelMeta]) + $media + [
            'conversation_id' => $conversation->identifier(),
            'direction' => 'out',
            'author_type' => $authorType,
            'author_id' => $authorId,
            'kind' => $kind,
            'body' => $body,
            // §14: outbound carries a detected language too — Doc 09's
            // translation features read it on both directions of the thread.
            'language' => app(LanguageDetector::class)->detect($body),
            'delivery_state' => 'queued',
            'client_idempotency_key' => $idempotencyKey,
        ]);
    }

    /**
     * §13's staff-editable alt text for one stored image. The SLOT and this
     * writer are Doc 04's obligation; the editing surface (and the KB reuse it
     * feeds) belong to Doc 07 and Doc 10. Writes only the alt slot — it can
     * never touch scan_status or storage_key, so no accessibility edit can
     * change what a scan decided (SEC-04's absence stays an absence).
     */
    public function setMediaAltText(Message $message, int $index, ?string $altText): void
    {
        $this->updateMediaItem($message, $index, ['alt_text' => $altText]);
    }

    /**
     * Doc 04 T-03: ONE session at a time may look up and insert under a key. Two requests
     * with one key at the same moment (two inbox tabs sending the same waiting reply) would
     * otherwise both find nothing and both write.
     *
     * Transaction-scoped: PostgreSQL releases it at commit or rollback, so nothing leaks.
     * The single-number advisory space, apart from the lane worker's two-number tenant lock.
     * A hash collision only makes two unrelated sends wait for each other once.
     */
    public function lockIdempotencyKey(Conversation $conversation, string $key): void
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('the idempotency lock needs an open transaction — it is released at commit.');
        }

        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [
            sprintf('idem:%s:%s:%s', $this->tenantOf($conversation), $conversation->identifier(), $key),
        ]);
    }

    private function tenantOf(Conversation $conversation): string
    {
        $tenantId = $conversation->getAttribute('tenant_id');

        return is_string($tenantId) ? $tenantId : throw new \LogicException('a conversation without a tenant cannot hold an idempotency key.');
    }

    /** The internal NOTE saved under this key (Doc 07 FR-29: a note is a send too). Never a customer-facing row. */
    public function findNoteByIdempotencyKey(Conversation $conversation, string $key): ?Message
    {
        return Message::query()
            ->where('conversation_id', $conversation->identifier())
            ->where('kind', 'note')
            ->where('client_idempotency_key', $key)
            ->orderBy('created_at')
            ->orderBy('id')
            ->first();
    }

    /**
     * The OUTBOUND message sent under this key, part 1 of a split text (T-03: retries
     * must find the original, never write a sibling). Never a note.
     */
    public function findByIdempotencyKey(Conversation $conversation, string $key): ?Message
    {
        return Message::query()
            ->where('conversation_id', $conversation->identifier())
            ->where('direction', 'out')
            ->where('client_idempotency_key', $key)
            ->orderBy('created_at')
            ->orderBy('id')
            ->first();
    }

    /**
     * One thread page in display order (FR-07; §12's cursor-by-(created_at,id)).
     * 50/page is the §12 profile; C-05's ceiling still governs.
     *
     * @return CursorPage<\stdClass>
     */
    public function threadPage(Conversation $conversation, CursorPagination $pagination): CursorPage
    {
        return $pagination->paginateByTimestampAndId(
            DB::table('messages')
                ->where('tenant_id', $conversation->getAttribute('tenant_id'))
                ->where('conversation_id', $conversation->identifier())
                ->select(['id', 'created_at', 'direction', 'author_type', 'kind', 'body', 'media', 'delivery_state', 'edited_at', 'deleted_at', 'channel_occurred_at']),
            'created_at',
        );
    }

    /**
     * The delivery-state write half of FR-13's machine — legality lives in
     * DeliveryStateMachine; this is the only door to the column (T-01/R-05).
     * `$deliveryError === null` leaves the existing delivery_error untouched.
     *
     * @param  array<string, mixed>|null  $deliveryError
     */
    public function updateDeliveryState(Message $message, string $state, ?array $deliveryError = null): void
    {
        $this->writeDeliveryState(Message::query()->whereKey($message->identifier()), $message, $state, $deliveryError);
    }

    /**
     * The same write, only while the row is still in `$from`.
     *
     * @param  array<string, mixed>|null  $deliveryError
     * @return bool false when another process moved the row first; `$message` then shows its real state
     */
    public function moveDeliveryState(Message $message, string $from, string $to, ?array $deliveryError = null): bool
    {
        return $this->writeDeliveryState(
            Message::query()->whereKey($message->identifier())->where('delivery_state', $from),
            $message,
            $to,
            $deliveryError,
        ) === 1;
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder<Message>  $row
     * @param  array<string, mixed>|null  $deliveryError
     */
    private function writeDeliveryState(\Illuminate\Database\Eloquent\Builder $row, Message $message, string $state, ?array $deliveryError): int
    {
        $update = ['delivery_state' => $state];

        if ($deliveryError !== null) {
            $update['delivery_error'] = json_encode($deliveryError, JSON_THROW_ON_ERROR);
        }

        $written = $row->update($update);
        $message->refresh();

        return $written;
    }

    /**
     * The parts of one split text, in order (Doc 05 FR-16; `channel_meta.split`, ADR 0025).
     *
     * @return list<Message>
     */
    public function splitParts(Message $part): array
    {
        $split = $part->splitPosition();
        if ($split === null) {
            return [$part];
        }

        return array_values(Message::query()
            ->where('conversation_id', $part->conversation_id)
            ->where('direction', 'out')
            ->where('channel_meta->split->id', $split['id'])
            ->orderByRaw("(channel_meta->'split'->>'index')::int")
            ->get()
            ->all());
    }

    /**
     * The messages that one press of Send wrote, in order: the text (or its parts) and one for each file
     * (`channel_meta.send`, ADR 0083). A send without files is its split text.
     *
     * @return list<Message>
     */
    public function sendParts(Message $part): array
    {
        $send = $part->channel_meta['send'] ?? null;
        if (! is_array($send) || ! is_string($send['id'] ?? null)) {
            return $this->splitParts($part);
        }

        return array_values(Message::query()
            ->where('conversation_id', $part->conversation_id)
            ->where('direction', 'out')
            ->where('channel_meta->send->id', $send['id'])
            ->orderByRaw("(channel_meta->'send'->>'index')::int")
            ->get()
            ->all());
    }

    /**
     * Patch ONE media item in the jsonb array (FR-10 step 5's scan_status
     * lifecycle: pending → scanning|clean|infected|failed|quarantined_pending|
     * rejected — the FR-06 trio plus EC-02's rejected and EC-11's held states).
     *
     * The database changes only this item of the row as it is now, so two workers with two items
     * of one message do not put back each other's old state.
     *
     * @param  array<string, mixed>  $patch
     * @param  string|null  $stampedAt  a field that gets the database's time (C-11)
     * @param  int|null  $ofAttempt  write only while the item is not at its end and this is its newest attempt
     * @return bool false when $ofAttempt was given and does not hold: nothing was written
     */
    public function updateMediaItem(Message $message, int $index, array $patch, ?string $stampedAt = null, ?int $ofAttempt = null): bool
    {
        if (! array_key_exists($index, $message->media)) {
            throw new \DomainException(sprintf('message %s has no media item %d.', $message->identifier(), $index));
        }

        $written = DB::update(<<<'SQL'
            UPDATE messages
               SET media = jsonb_set(media, ARRAY[CAST(:at AS text)],
                                     (media->CAST(:item AS int)) || CAST(:patch AS jsonb)
                                     || CASE WHEN CAST(:stamp AS text) IS NULL THEN '{}' ELSE jsonb_build_object(CAST(:stamp AS text), clock_timestamp()) END),
                   updated_at = clock_timestamp()
             WHERE id = :id AND tenant_id = :tenant
               AND (CAST(:attempt AS int) IS NULL
                    OR (coalesce(media->CAST(:item AS int)->>'scan_status', 'pending') IN ('pending', 'scanning')
                        AND coalesce((media->CAST(:item AS int)->>'scan_attempts')::int, 0) = CAST(:attempt AS int)))
            SQL, [
            'at' => (string) $index,
            'item' => $index,
            'patch' => json_encode((object) $patch, JSON_THROW_ON_ERROR),
            'stamp' => $stampedAt,
            'id' => $message->identifier(),
            'tenant' => $message->getAttribute('tenant_id'),
            'attempt' => $ofAttempt,
        ]);
        $message->refresh();

        return $written === 1;
    }

    /** FR-06 / §14 for a message without words of its own: its language is known when the voice is written down. */
    public function setLanguageIfUnknown(Message $message, ?string $language): void
    {
        if ($language !== null && Message::query()->whereKey($message->identifier())->whereNull('language')->update(['language' => $language]) === 1) {
            $message->refresh();
        }
    }

    /** Did an attempt for this item start less than so many seconds ago (database time, C-11)? */
    public function mediaAttemptWithin(Message $message, int $index, int $seconds): bool
    {
        return Message::query()->whereKey($message->identifier())
            ->whereRaw("(media->CAST(? AS int)->>'attempt_at')::timestamptz > clock_timestamp() - make_interval(secs => ?)", [$index, $seconds])
            ->exists();
    }

    /**
     * A SYSTEM thread marker (EC-02's media_rejected note, EC-11's staff
     * notice): kind=system, no delivery lifecycle, structurally undeliverable —
     * DeliverableKind has no System case (SEC-07), so no adapter can ever
     * serialize one. The renderer (Doc 07) maps channel_meta.system_code to its
     * i18n string; the row itself carries no user-visible text (N-03).
     *
     * @param  array<string, mixed>  $meta
     */
    public function persistSystemMarker(Conversation $conversation, string $systemCode, array $meta = []): Message
    {
        return Message::query()->create([
            'conversation_id' => $conversation->identifier(),
            'direction' => 'in',
            'author_type' => 'system',
            'kind' => 'system',
            'body' => null,
            'channel_meta' => ['system_code' => $systemCode] + $meta,
        ]);
    }

    /** The channel's own id for a sent message, recorded once the adapter reports it. */
    public function recordExternalMessageId(Message $message, string $externalMessageId, ?Conversation $sentOn = null): void
    {
        $line = $sentOn?->business_connection_id;

        Message::query()->whereKey($message->identifier())->update(['external_message_id' => $externalMessageId]);
        if (is_string($line) && $line !== '') {
            // The number only means something together with the line that gave it (FR-21).
            DB::update(
                "UPDATE messages SET channel_meta = channel_meta || jsonb_build_object('connection_id', ?::text) WHERE id = ?",
                [$line, $message->identifier()],
            );
        }
        $message->refresh();
    }

    /**
     * The row of THIS conversation that carries this channel-native id (FR-21: an inbound whose
     * external id already exists IS an edit — the frozen FR-08 contract needs no edit flag). The
     * partial index (tenant, external_message_id) serves it.
     *
     * A channel may number its messages per chat, so the same number in another chat is another
     * message. One conversation can also hold several lines (Doc 05 FR-11), each with numbers of
     * its own: a message whose adapter REPORTS a line is matched on every name of that line. An
     * outbound row without a line matches nothing there: a customer's message must never replace a
     * staff reply.
     *
     * @param  list<string>|array{null}|null  $lines  the names of its line; [null] = it came in on the
     *                                                endpoint itself; null = this channel has no lines
     */
    public function findByExternalMessageId(Conversation $conversation, string $externalMessageId, ?array $lines = null): ?Message
    {
        $query = Message::query()
            ->where('conversation_id', $conversation->identifier())
            ->where('external_message_id', $externalMessageId);

        if ($lines === [null]) {
            $query->where('direction', 'in')->whereRaw("channel_meta->>'connection_id' IS NULL");
        } elseif ($lines !== null) {
            $query->whereIn(DB::raw("channel_meta->>'connection_id'"), $lines);
        }

        return $query->orderBy('id')->first();
    }

    /** One row by id, tenant-scoped (the lane worker's lookup). */
    public function findById(string $messageId): ?Message
    {
        return Message::query()->whereKey($messageId)->first();
    }

    /** Address one row in this conversation (partition-safe: id + conversation scope). */
    public function findInConversation(Conversation $conversation, string $messageId): ?Message
    {
        return Message::query()
            ->where('conversation_id', $conversation->identifier())
            ->whereKey($messageId)
            ->first();
    }
}
