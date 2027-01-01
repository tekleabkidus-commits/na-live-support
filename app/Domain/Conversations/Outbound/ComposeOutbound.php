<?php

declare(strict_types=1);

namespace App\Domain\Conversations\Outbound;

use App\Domain\Conversations\Adapters\AdapterRegistry;
use App\Domain\Conversations\Adapters\CarriesFiles;
use App\Domain\Conversations\Adapters\DeliverableKind;
use App\Domain\Conversations\Adapters\SplitsLongText;
use App\Domain\Conversations\Files\FileGone;
use App\Domain\Conversations\Files\ReplyFiles;
use App\Domain\Conversations\Messages\LanguageDetector;
use App\Domain\Conversations\Storage\MessageRepository;
use App\Jobs\Conversations\EnqueueOutboundLane;
use App\Jobs\Conversations\GenerateThumbnails;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageUpload;
use App\Support\Events\EventPublisher;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * FR-12: every compose source — agent (Doc 07), AI (Doc 09), automation
 * (Doc 12), system — enters HERE and only here: one transaction writes the row
 * in `queued` plus its `message.queued` outbox event, and the lane push rides an
 * afterCommit job on the channel's outbound family (C-06: the queue leg never
 * outruns the commit).
 *
 * T-03's outbound half: a caller-supplied idempotency key finds the ORIGINAL row
 * on retry — an offline composer reconciling (§9) or a double-clicked send never
 * writes a sibling. Uniqueness is a transaction-level advisory lock on tenant +
 * conversation + key, taken around the lookup AND the insert, plus the compose path's
 * single door — not a DB unique (the messages migration records why a partitioned
 * unique cannot span retries across a month boundary). Two requests with one key at
 * the same moment therefore write one row: the second waits, then finds the first.
 * A caller that is inside its own transaction holds the lock until that one ends.
 *
 * BR-02's early half: composing INTO a blocked conversation refuses immediately
 * with `conversation_blocked` — automations included, no exceptions. (EC-04 —
 * blocked BETWEEN compose and send — is the lane worker's check.)
 *
 * A TEXT LONGER THAN THE CHANNEL TAKES (Doc 05 FR-16, ADR 0025) becomes several rows,
 * written in one transaction and pushed onto the lane together: part 1 carries the
 * caller's idempotency key and is what compose() returns, so a repeated compose still
 * finds the original and writes no second set.
 *
 * kind=note never composes here: notes are not deliverable (SEC-07's type-level
 * exclusion — DeliverablePayload has no note constructor) and take the notes
 * path (step 6). The guard below just makes the refusal loud and named.
 */
final class ComposeOutbound
{
    public function __construct(
        private readonly MessageRepository $messages,
        private readonly EventPublisher $events,
        private readonly AdapterRegistry $registry,
        private readonly \App\Domain\Customers\Blocking\CustomerSendGuard $customerGuard,
        private readonly OutboundLanes $lanes,
        private readonly ReplyFiles $files,
    ) {}

    /**
     * @param  array<string, mixed>  $channelMeta  COUNTERSIGNED CORE EDIT (S09 step 10 packet): passthrough to persistOutbound, nothing else
     */
    public function compose(
        Conversation $conversation,
        string $authorType,
        ?string $authorId,
        string $kind,
        ?string $body,
        ?string $idempotencyKey = null,
        array $channelMeta = [],
    ): Message {
        $result = $this->composeOnce($conversation, $authorType, $authorId, $kind, $body, $idempotencyKey, $channelMeta);

        if (! $result->created) {
            // A repeated Send for a reply that still waits and is in no lane puts it back
            // (the lane is a list on the queue cache, and the cache can lose it).
            $this->pushAgain($conversation, $result->message);
        }

        return $result->message;
    }

    /**
     * compose(), and whether THIS call created the message: a repeat under a known key
     * answers the original with created=false and writes, publishes and pushes nothing.
     *
     * With `$fileIds` (Doc 07 FR-18, ADR 0083) one send is several messages, one for each file, written in one
     * transaction and pushed onto the lane together. The text goes under the first file when it fits there,
     * else in front of the files as a message of its own.
     *
     * @param  array<string, mixed>  $channelMeta
     * @param  list<string>  $fileIds  the sender's own files that wait in this chat (ReplyFiles)
     *
     * @throws FileGone
     */
    public function composeOnce(
        Conversation $conversation,
        string $authorType,
        ?string $authorId,
        string $kind,
        ?string $body,
        ?string $idempotencyKey = null,
        array $channelMeta = [],
        array $fileIds = [],
    ): ComposeResult {
        if ($kind === 'note') {
            throw new DomainException('notes are not deliverable and never compose as outbound (SEC-07/BR-01) — use the notes path.');
        }

        if ($conversation->state === 'blocked') {
            throw new DomainException('conversation_blocked: no outbound to a blocked conversation, no exceptions (BR-02).');
        }

        // RULED CORE EDIT (S08 escalation #2, plan-forecast accepted at the
        // plan audit, landing ordered at the step-6 acceptance): Doc 08
        // T-06's SECOND BELT — the customer-level guard, checked on every
        // outbound so a conversation created MID-CASCADE is still refused and
        // a crashed cascade cannot open a gap (FS-04). Sabotage #8 removes
        // this call and AC-06's mid-cascade clause goes red.
        if ($this->customerGuard->refuses($conversation->customer_id)) {
            throw new DomainException('customer_blocked: this customer is blocked on every channel — nothing can be sent (Doc 08 FR-18/T-06).');
        }

        // COUNTERSIGNED CORE EDIT (S12 PACKET P-SEND, batch-C checkpoint):
        // Doc 12 T-06's staff half — "unresolved detection blocks at the send
        // API, not only UI". A deliverable body carrying an unresolved
        // {{variable}} pill refuses with the stable code (C-04); notes never
        // reach here (the guard above), so a DRAFT may hold pills — a SEND
        // may not. The automation half is SendMacroReplyAction's.
        if ($body !== null && \App\Domain\Macros\MacroGuard::unresolvedIn($body) !== []) {
            throw new DomainException('blank_variable: the body carries unresolved variable pills — resolve or remove them before sending (Doc 12 T-06/BR-04).');
        }

        $parts = DB::transaction(function () use ($conversation, $authorType, $authorId, $kind, $body, $idempotencyKey, $channelMeta, $fileIds): array|Message {
            if ($idempotencyKey !== null) {
                // T-03: lock, THEN look, THEN write — one session at a time per key.
                $this->messages->lockIdempotencyKey($conversation, $idempotencyKey);
                $original = $this->messages->findByIdempotencyKey($conversation, $idempotencyKey);

                if ($original instanceof Message) {
                    return $original; // the retry finds the original, never a sibling
                }
            }

            $rows = $this->rows($conversation, $kind, $body, $this->files->take($conversation, $authorId, $fileIds));
            $sendId = $fileIds !== [] && count($rows) > 1 ? (string) Str::uuid7() : null;
            $parts = [];

            foreach ($rows as $i => $row) {
                // The table counts BYTES (messages_body_size_check). Said here, as a refusal
                // the caller can answer — never a failed insert it would take for a server error.
                if ($row['text'] !== null && strlen($row['text']) > MessageRepository::MAX_BODY_BYTES) {
                    throw new BodyTooLong('body_too_long: one message holds at most '.MessageRepository::MAX_BODY_BYTES.' bytes.');
                }

                $part = $this->messages->persistOutbound(
                    $conversation, $authorType, $authorId, $row['kind'], $row['text'],
                    // Each part is its own send, so each needs its own key at the channel.
                    $i === 0 || $idempotencyKey === null ? $idempotencyKey : hash('sha256', $idempotencyKey.'#'.($i + 1)),
                    ($i === 0 ? $channelMeta : []) + $row['meta']
                        + ($sendId === null ? [] : ['send' => ['id' => $sendId, 'index' => $i + 1, 'total' => count($rows)]]),
                    $row['file'],
                );

                $this->events->publish('message.queued', [
                    'tenant_id' => $conversation->getAttribute('tenant_id'),
                    'message_id' => $part->identifier(),
                    'conversation_id' => $conversation->identifier(),
                ]);

                if ($part->kind === DeliverableKind::Photo->value) {
                    GenerateThumbnails::dispatch($part->identifier(), 0)->onQueue('media');
                }

                $parts[] = $part;
            }

            return $parts;
        });

        if ($parts instanceof Message) {
            return new ComposeResult($parts, false);
        }

        $message = array_shift($parts);

        // afterCommit by bus default (C-06): the lane learns of the row only
        // after the row exists for every reader.
        EnqueueOutboundLane::dispatch(
            $conversation->identifier(),
            $message->identifier(),
            array_map(static fn (Message $part): string => $part->identifier(), $parts),
        )
            ->onQueue($this->registry->outboundFamily($conversation->channel));

        return new ComposeResult($message, true);
    }

    /**
     * Is this the text, and are these the files, that the stored send carries? A key belongs to one exact
     * reply, so a door that sees a known key with something else must not answer "sent". Exact for a
     * long text that left as several parts. A part that was edited or deleted since no
     * longer holds the original text: then the question cannot be answered, and is not asked.
     *
     * @param  list<string>  $fileIds
     */
    public function carriesText(Conversation $conversation, Message $stored, string $body, array $fileIds = []): bool
    {
        $texts = [];
        $files = [];

        foreach ($this->messages->sendParts($stored) as $part) {
            if ($part->getAttribute('edited_at') !== null || $part->getAttribute('deleted_at') !== null) {
                return true;
            }
            if ($part->body !== null) {
                $texts[] = $part->body;
            }
            $media = $part->getAttribute('media'); // null on a row that was only just written
            array_push($files, ...(is_array($media) ? array_column($media, 'upload_id') : []));
        }

        return $files === $fileIds
            && ($texts === [$body] || $texts === ($body === '' ? [] : $this->texts($conversation, 'text', $body)));
    }

    /**
     * A repeated Send for a reply that is still `queued` and in NO lane puts that same row
     * back (with the later parts of the same send that still wait). The lane is a list on
     * the queue cache; when the cache lost it — or the queue was down right after the commit,
     * and the caller was told "server error" — the row waited for ever and pressing Send
     * again did nothing. No new row, no new key, no event: T-03 holds, and the lane worker
     * still decides the send from the row's state — a row that was sent is never sent again.
     *
     * Only what is MISSING from the lane goes back. Outside every transaction of the
     * look-up: the lane is on the queue cache, not in the database.
     *
     * @return bool false when the row no longer waits (it left the queue) — nothing is pushed
     */
    public function pushAgain(Conversation $conversation, Message $original): bool
    {
        if ($original->delivery_state !== DeliveryState::Queued->value) {
            return false;
        }

        $inLane = $this->lanes->entries($conversation->identifier());
        $missing = [];

        foreach ($this->messages->sendParts($original) as $part) {
            if ($part->delivery_state === DeliveryState::Queued->value && ! in_array($part->identifier(), $inLane, true)) {
                $missing[] = $part->identifier();
            }
        }

        if ($missing === []) {
            return true;
        }

        // Part 1 still waits in the lane and only later parts are gone: each goes back to
        // its own place, so no other reply ends up between the parts of one send.
        if ($missing[0] !== $original->identifier()) {
            foreach ($missing as $partId) {
                $this->lanes->putInOrder($conversation->identifier(), $partId);
            }

            return true;
        }

        EnqueueOutboundLane::dispatch($conversation->identifier(), array_shift($missing), $missing)
            ->onQueue($this->registry->outboundFamily($conversation->channel));

        return true;
    }

    /**
     * The messages of one send, in sending order.
     *
     * @param  list<MessageUpload>  $files
     * @return non-empty-list<array{kind: string, text: string|null, meta: array<string, mixed>, file: MessageUpload|null}>
     */
    private function rows(Conversation $conversation, string $kind, ?string $body, array $files): array
    {
        $under = $files !== [] && $body !== null && $body !== '' && $this->captionFits($conversation, $body) ? $body : null;
        $texts = $under !== null || ($files !== [] && ($body ?? '') === '') ? [] : $this->texts($conversation, $kind, $body);
        $splitId = count($texts) > 1 ? (string) Str::uuid7() : null;
        $rows = [];

        foreach ($texts as $i => $text) {
            $split = $splitId === null ? [] : ['split' => ['id' => $splitId, 'index' => $i + 1, 'total' => count($texts)]];
            $rows[] = ['kind' => $kind, 'text' => $text, 'meta' => $split, 'file' => null];
        }
        foreach ($files as $i => $file) {
            $rows[] = ['kind' => $file->kind, 'text' => $i === 0 ? $under : null, 'meta' => [], 'file' => $file];
        }

        return $rows === [] ? throw new LogicException('a send without text and without files.') : $rows;
    }

    private function captionFits(Conversation $conversation, string $body): bool
    {
        $adapter = $this->registry->adapter($conversation->channel);

        return $adapter instanceof CarriesFiles
            ? $adapter->captionFits($body)
            : mb_strlen($body) <= $adapter->capabilities()->maxText;
    }

    /**
     * The body as the message(s) this channel can carry — one, unless the adapter splits.
     *
     * @return non-empty-list<string|null>
     */
    private function texts(Conversation $conversation, string $kind, ?string $body): array
    {
        $adapter = $this->registry->adapter($conversation->channel);

        if ($kind !== 'text' || $body === null || ! $adapter instanceof SplitsLongText) {
            return [$body];
        }

        $parts = $adapter->splitText($body, app(LanguageDetector::class)->detect($body) ?? 'en');

        return $parts === [] ? [$body] : $parts;
    }
}
