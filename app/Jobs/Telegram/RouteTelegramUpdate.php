<?php

declare(strict_types=1);

namespace App\Jobs\Telegram;

use App\Domain\Conversations\Adapters\AdapterRegistry;
use App\Domain\Conversations\Inbound\DeadLetterLineClosed;
use App\Domain\Conversations\Inbound\DeadLetters;
use App\Domain\Conversations\Inbound\InboundEntryPoints;
use App\Domain\Conversations\Revisions\MessageEditing;
use App\Domain\Conversations\Storage\ConversationRepository;
use App\Domain\Telegram\Api\TelegramApi;
use App\Domain\Telegram\Api\TelegramApiError;
use App\Domain\Telegram\Api\TelegramTransportError;
use App\Domain\Telegram\Connections\AccountLines;
use App\Domain\Telegram\Connections\ConnectionLifecycle;
use App\Domain\Telegram\Direct\CallbackNonce;
use App\Domain\Telegram\Direct\DeepLinkResolver;
use App\Domain\Telegram\Inbound\ContentLine;
use App\Domain\Telegram\Inbound\EarlyDeletions;
use App\Domain\Telegram\Inbound\WhileSwitchedOff;
use App\Jobs\Conversations\NormalizeInbound;
use App\Models\Message;
use App\Models\TelegramBot;
use App\Support\Events\CausationTrace;
use App\Support\Events\EventPublisher;
use App\Support\Tenancy\TenantAware;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * The adapter-side update router (S23 plan, inherited row 3): one queued hop
 * on `telegram-in` fanning each accepted update to its DOOR. Non-message
 * updates cannot produce a NormalizedInbound — that is WHY this hop exists
 * adapter-side instead of as a core edit.
 *
 * Doors, per flow (the plan's row-3 table made code):
 *  - message / business_message / edited_*  → NormalizeInbound (the Doc 04
 *    inbound discipline; a direct /start with a deep-link payload FIRST
 *    records FR-26 acquisition metadata via DeepLinkResolver (S23 step 12);
 *    edits land on the FR-21 revision path via the persister's
 *    existing-external-id detection — the redelivery-vs-edit guard is Doc
 *    04's and is re-proven, not rebuilt).
 *  - deleted_business_messages → MessageEditing::customerDeleted per id
 *    (FR-12 tombstones through the existing revision door).
 *  - callback_query → SEC-06 first: nonce validated single-use, ACK via
 *    answerCallbackQuery within its 1 s budget (FR-14) — first act of this
 *    job; invalid/replayed answers the neutral toast and logs. Flow-target
 *    EXECUTION is Docs 09/10/12's (pre-agreed bucket); the designer arrives
 *    at step 9.
 *  - my_chat_member → FR-15: telegram.bot_blocked|unblocked through the
 *    outbox (closed payloads), once per {bot}:{update_id} (FR-11's dedupe key, C-09).
 *  - business_connection → the FR-07…10 lifecycle machinery (S23 step 6);
 *    logged-and-held until that step lands. Dev has no public ingress
 *    (A-24), so no real update can reach the gap.
 *
 * OWNER-PHONE DETECTION (T-03/FR-11): a business_message whose from.id
 * equals the connection's account_user_id is the owner replying from the
 * phone — marked on the envelope; the persist-side attribution contract gap
 * is escalated at the step-5 checkpoint.
 */
final class RouteTelegramUpdate implements ShouldQueue
{
    use Dispatchable, Queueable, TenantAware;

    /** Doc 04 FS-05: ×3 like the step after it, then the dead-letter page. */
    public int $tries = 3;

    /** @var list<int> seconds before the second and the third try: long enough for a database restart */
    public array $backoff = [5, 120];

    /**
     * When the webhook took the update in, in DB time (C-11). Not a constructor property: a job
     * queued before this field existed must still open.
     */
    public ?string $receivedAt = null;

    /** @param array<string, mixed> $update */
    public function __construct(
        public readonly string $botId,
        public readonly array $update,
        ?string $receivedAt = null,
    ) {
        $this->receivedAt = $receivedAt;
        $this->captureTenant();
        $this->onQueue('telegram-in');
    }

    public function handle(
        AdapterRegistry $registry,
        MessageEditing $editing,
        CallbackNonce $nonces,
        TelegramApi $api,
        EventPublisher $events,
        ConnectionLifecycle $connections,
        DeepLinkResolver $deepLinks,
        ConversationRepository $conversations,
    ): void {
        $update = $this->update;

        // FS-02's no-inbound heartbeat: ANY accepted update proves Telegram
        // can reach us. Pinned provenance (clock_timestamp() in the UPDATE —
        // the plan's last_inbound_at ruling); job latency is seconds against
        // a minutes-scale threshold, stated in the migration docblock.
        DB::update(
            'UPDATE telegram_bots SET last_inbound_at = clock_timestamp() WHERE id = ?',
            [$this->botId],
        );

        // Doc 16 FR-12: a module that is off keeps the update until it is on again.
        if (app(WhileSwitchedOff::class)->parks($this->botId, $update, $this->receivedAt)) {
            return;
        }

        // business_connection is the lifecycle's input (FR-07…10) — handled
        // BEFORE messages so a same-batch connect is applied first.
        if (is_array($update['business_connection'] ?? null)) {
            /** @var array<string, mixed> $connection */
            $connection = $update['business_connection'];
            $connections->applyUpdate($this->botId, $connection, $this->receivedAt);

            return;
        }

        if (isset($update['message']) || isset($update['business_message'])
            || isset($update['edited_message']) || isset($update['edited_business_message'])) {
            // SEC-04 NEVER-ROUTES: a business message on a connection no admin
            // has confirmed, or that is gone, is NOT routed — the
            // attacker-connects-their-account defence. Direct messages (no
            // connection id) are unaffected.
            if (! $this->connectionRoutable($update)) {
                Log::info('telegram business message held: connection not confirmed, or disconnected', [
                    'metric' => 'telegram.connection.unrouted_hold',
                    'bot_id' => $this->botId,
                    'update_id' => $update['update_id'] ?? null,
                ]);

                return;
            }

            // "Someone pinned a message" is not something a customer said.
            if ($this->isServiceMessage($update)) {
                Log::info('telegram service message dropped', [
                    'metric' => 'telegram.service_message.dropped',
                    'bot_id' => $this->botId,
                    'update_id' => $update['update_id'] ?? null,
                ]);

                return;
            }

            // FR-26: a DIRECT /start with a deep-link payload records
            // acquisition metadata (first-wins, write-once). Adapter-side —
            // keyed by the conversation's own (bot, chat) identity, so it
            // needs no ordering against the Doc 04 persist. Unknown payloads
            // parse to null and the message proceeds untouched.
            $this->recordDeepLink($update, $deepLinks);

            NormalizeInbound::dispatch('telegram', $this->botId, [
                'bot' => $this->botId,
                'update' => $update,
                'owner_phone' => $this->isOwnerPhone($update),
            ])->onQueue($registry->inboundFamily('telegram'));

            return;
        }

        if (is_array($update['deleted_business_messages'] ?? null)) {
            $this->tombstone($update['deleted_business_messages'], $editing, $conversations);

            return;
        }

        if (is_array($update['callback_query'] ?? null)) {
            $this->callback($update['callback_query'], $nonces, $api);

            return;
        }

        if (is_array($update['my_chat_member'] ?? null)) {
            $this->chatMember($update['my_chat_member'], $events);

            return;
        }

        // Anything else: counted, never silently invisible. Type only — no
        // payload content (SEC-03/T-07).
        Log::info('telegram update type not handled', [
            'bot_id' => $this->botId,
            'update_type' => 'unknown',
            'update_id' => $update['update_id'] ?? null,
        ]);
    }

    /**
     * FR-26: parse a direct message's text as a deep-linked /start and
     * record the acquisition. Business messages never carry deep links
     * (t.me/{bot}?start targets the bot chat), so only the plain `message`
     * line is inspected.
     *
     * @param  array<string, mixed>  $update
     */
    private function recordDeepLink(array $update, DeepLinkResolver $deepLinks): void
    {
        $message = is_array($update['message'] ?? null) ? $update['message'] : null;
        if ($message === null) {
            return;
        }

        $text = $message['text'] ?? null;
        $chatId = is_array($message['chat'] ?? null) ? ($message['chat']['id'] ?? null) : null;
        if (! is_string($text) || ! is_scalar($chatId)) {
            return;
        }

        $acquisition = $deepLinks->parse($text);
        if ($acquisition === null) {
            return;
        }

        $deepLinks->record($this->botId, (string) $chatId, $acquisition['source'], $acquisition['context']);
    }

    /**
     * SEC-04/EC-03: a business message routes when its connection takes in messages.
     * A direct message (no business_connection_id) always routes.
     *
     * @param  array<string, mixed>  $update
     */
    private function connectionRoutable(array $update): bool
    {
        $message = is_array($update['business_message'] ?? null) ? $update['business_message']
            : (is_array($update['edited_business_message'] ?? null) ? $update['edited_business_message'] : null);

        if ($message === null) {
            return true; // direct message — no connection gate
        }

        $connectionId = $message['business_connection_id'] ?? null;
        if (! is_string($connectionId) || $connectionId === '') {
            return true;
        }

        return app(AccountLines::class)->takesInMessages($this->botId, $connectionId);
    }

    /** @param array<string, mixed> $update */
    private function isServiceMessage(array $update): bool
    {
        $message = $update['message'] ?? $update['business_message'] ?? $update['edited_message'] ?? $update['edited_business_message'] ?? null;

        return is_array($message) && ContentLine::isService($message);
    }

    /** @param array<string, mixed> $update */
    private function isOwnerPhone(array $update): bool
    {
        $message = is_array($update['business_message'] ?? null) ? $update['business_message']
            : (is_array($update['edited_business_message'] ?? null) ? $update['edited_business_message'] : null);

        if ($message === null) {
            return false;
        }

        $connectionId = $message['business_connection_id'] ?? null;
        $fromId = is_array($message['from'] ?? null) ? ($message['from']['id'] ?? null) : null;

        if (! is_string($connectionId) || ! is_int($fromId)) {
            return false;
        }

        return DB::table('telegram_business_connections')
            ->where('bot_id', $this->botId)
            ->where('connection_id', $connectionId)
            ->where('account_user_id', $fromId)
            ->exists();
    }

    /** @param array<array-key, mixed> $payload */
    private function tombstone(array $payload, MessageEditing $editing, ConversationRepository $conversations): void
    {
        $ids = is_array($payload['message_ids'] ?? null) ? $payload['message_ids'] : [];
        $chatId = is_array($payload['chat'] ?? null) ? ($payload['chat']['id'] ?? null) : null;
        $connectionId = $payload['business_connection_id'] ?? null;
        if (! is_scalar($chatId) || ! is_string($connectionId)) {
            return; // Telegram numbers messages per chat and account: without them the number means nothing
        }
        $lines = app(AccountLines::class)->idsOf($this->botId, $connectionId);
        $early = app(EarlyDeletions::class);
        $find = function (string $externalId) use ($conversations, $chatId, $lines): ?Message {
            $conversation = $conversations->find('telegram', $this->botId, (string) $chatId);

            return $conversation === null ? null : Message::query()
                ->where('conversation_id', $conversation->identifier())
                ->where('external_message_id', $externalId)
                ->where('direction', 'in')
                ->whereIn(DB::raw("channel_meta->>'connection_id'"), $lines)
                ->first();
        };

        foreach ($ids as $externalId) {
            if (! is_scalar($externalId)) {
                continue;
            }
            $message = $find((string) $externalId);
            if ($message === null) {
                // It may still be on its way here: noted first, then looked for once more (Doc 16 EC-06).
                $early->note($this->botId, (string) $chatId, (string) $externalId, $connectionId);
                $message = $find((string) $externalId);
                if ($message !== null) {
                    $early->apply($this->botId, (string) $chatId, (string) $externalId, $connectionId, static fn (): Message => $editing->customerDeleted($message));
                }
            } elseif ($message->getAttribute('deleted_at') === null) {
                $editing->customerDeleted($message); // FR-12: the existing door
            }
        }
    }

    /**
     * Doc 04 FS-05: the last try failed — keep the whole update where the dead-letter page lists
     * it. The worker calls this outside the job middleware; park() binds the tenant itself.
     */
    public function failed(?Throwable $error): void
    {
        if (! is_string($this->tenantId) || $this->tenantId === '') {
            return; // dispatched without a tenant: nowhere to park, the failed_jobs row is the record
        }

        app(DeadLetters::class)->park(
            tenantId: $this->tenantId,
            correlationId: $this->correlationId,
            channel: 'telegram',
            channelRefId: $this->botId,
            payload: [
                InboundEntryPoints::MARK => true,
                'bot' => $this->botId,
                'received_at' => $this->receivedAt,
                'update' => $this->update,
            ],
            claimant: null, // NormalizeInbound never ran, so no dedupe slot is taken
            attempts: (int) ($this->job?->attempts() ?? $this->tries),
            error: $error ?? new RuntimeException('telegram router failed with no exception recorded'),
        );
    }

    /**
     * The job a parked payload came from.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function fromParked(string $botId, array $payload): self
    {
        /** @var array<string, mixed> $update */
        $update = is_array($payload['update'] ?? null) ? $payload['update'] : [];
        $receivedAt = $payload['received_at'] ?? null;

        return new self($botId, $update, is_string($receivedAt) ? $receivedAt : null);
    }

    /**
     * If the account has reconnected since a payload was parked — by this job or by the normalizer,
     * both keep the update — its message goes in on the connection of today: the reply must leave on
     * a live line, and the chat must not move back to a dead one.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws DeadLetterLineClosed when the account does not take in messages now (SEC-04)
     */
    public static function onLineOfToday(string $botId, array $payload): array
    {
        $update = is_array($payload['update'] ?? null) ? $payload['update'] : [];

        foreach (['business_message', 'edited_business_message'] as $kind) {
            $connectionId = is_array($update[$kind] ?? null) ? ($update[$kind]['business_connection_id'] ?? null) : null;
            if (is_string($connectionId) && $connectionId !== '') {
                $update[$kind]['business_connection_id'] = app(AccountLines::class)->openIdFor($botId, $connectionId)
                    ?? throw new DeadLetterLineClosed('the support account of this message is not connected and confirmed');
                $payload['update'] = $update;
            }
        }

        return $payload;
    }

    /** @param array<array-key, mixed> $callback */
    private function callback(array $callback, CallbackNonce $nonces, TelegramApi $api): void
    {
        $callbackId = is_string($callback['id'] ?? null) ? $callback['id'] : '';
        $data = is_string($callback['data'] ?? null) ? $callback['data'] : '';

        $verdict = $nonces->validate($this->botId, $data, time());

        // FR-14: the ACK is this job's FIRST outward act either way; an
        // invalid/replayed callback gets the NEUTRAL toast (SEC-06 — the
        // answer leaks nothing about why).
        $bot = TelegramBot::query()->find($this->botId);
        $token = $bot?->bot_token;
        if (is_string($token) && $callbackId !== '') {
            try {
                $api->call($token, 'answerCallbackQuery', $verdict['valid']
                    ? ['callback_query_id' => $callbackId]
                    : ['callback_query_id' => $callbackId, 'text' => __('telegram.callback.neutral_toast')]);
            } catch (TelegramApiError|TelegramTransportError) {
                // Best-effort ACK: the 1 s budget means we never retry-loop here.
            }
        }

        if (! $verdict['valid']) {
            Log::info('telegram callback refused', [
                'metric' => 'telegram.callback.rejected',
                'reason' => $verdict['reason'],
                'bot_id' => $this->botId,
            ]);

            return;
        }

        // Valid: the flow target resolves through the indirection table when
        // the designer lands (step 9); until then the acceptance is logged.
        Log::info('telegram callback accepted', [
            'bot_id' => $this->botId,
            'flow_key' => $verdict['flow_key'],
        ]);
    }

    /** @param array<array-key, mixed> $member */
    private function chatMember(array $member, EventPublisher $events): void
    {
        $status = is_array($member['new_chat_member'] ?? null)
            ? ($member['new_chat_member']['status'] ?? null)
            : null;
        $chat = is_array($member['chat'] ?? null) ? $member['chat'] : [];

        if (! in_array($status, ['kicked', 'member'], true)) {
            return; // administrator/left etc. — not FR-15's blocked/unblocked pair
        }

        $name = $status === 'kicked' ? 'telegram.bot_blocked' : 'telegram.bot_unblocked';
        $updateId = $this->update['update_id'] ?? null;
        $delivery = is_int($updateId) ? CausationTrace::idFor('telegram-update', $this->botId, (string) $updateId) : null;

        // Its own transaction (Doc 01 T-03): a worker has none open. The bot row is the lock that
        // makes two deliveries of the same update take turns.
        DB::transaction(function () use ($events, $name, $chat, $delivery): void {
            TelegramBot::query()->whereKey($this->botId)->lockForUpdate()->first(['id']);
            if ($delivery !== null && CausationTrace::seen($name, $delivery)) {
                return;
            }
            $events->publish($name, [
                'tenant_id' => $this->tenantId,
                'bot_id' => $this->botId,
                'external_chat_id' => is_scalar($chat['id'] ?? null) ? (string) $chat['id'] : '',
            ], $delivery);
        });
    }
}
