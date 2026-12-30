<?php

declare(strict_types=1);

namespace App\Domain\Telegram\Connections;

use App\Support\Events\EventPublisher;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The business-connection lifecycle (Doc 05 FR-07…10, SEC-04, EC-01/02/03/05/06/11,
 * FS-04). Update-driven truth: states change ONLY from business_connection
 * updates (FR-09) except the admin confirm/reject/disconnect actions and
 * the archive cascade (FR-04).
 *
 * States: pending → active → paused ↔ active, and any → revoked.
 *  - pending  a fresh connection AWAITS admin confirmation (SEC-04); it NEVER
 *             routes (the routing guard refuses it) and alerts after
 *             10 min.
 *  - active   admin-confirmed "this is our account"; routes.
 *  - paused   no reply right (EC-03, redo step 2) or owner-side pause;
 *             inbound still flows once an admin has confirmed the account
 *             (SEC-04), outbound frozen.
 *  - revoked  owner disconnected / is_enabled=false (FR-10): channel_unreachable
 *             + outbound lane freeze + rescue data.
 *
 * EC-11: upsert by connection_id — the THREE real captured updates (one
 * connection, widening rights) collapse to ONE row, and a redelivery whose
 * state is unchanged emits NO event (idempotent).
 * EC-02: two admins racing the connect converge on that one row.
 * FS-04: >3 state transitions/hour collapse notifications into a digest;
 * the STATE stays truthful (the transition is still applied and recorded).
 */
final class ConnectionLifecycle
{
    private const FLAP_WINDOW_SECONDS = 3600;

    private const FLAP_THRESHOLD = 3;

    public function __construct(
        private readonly EventPublisher $events,
        private readonly TenantContext $context,
        private readonly RedisFactory $redis,
        private readonly ChannelUnreachableWriter $unreachable,
    ) {}

    /**
     * Apply a business_connection update (FR-07/FR-09). Returns the resolved state.
     *
     * @param  array<string, mixed>  $connection  the update's business_connection object
     * @param  string|null  $receivedAt  when the webhook took it in (DB time); an update that is
     *                                   tried again late must not undo a newer one
     */
    public function applyUpdate(string $botId, array $connection, ?string $receivedAt = null): string
    {
        $connectionId = is_string($connection['id'] ?? null) ? $connection['id'] : '';
        /** @var array<string, mixed> $user */
        $user = is_array($connection['user'] ?? null) ? $connection['user'] : [];
        $accountUserId = is_int($user['id'] ?? null) ? $user['id'] : 0;
        $isEnabled = ($connection['is_enabled'] ?? true) === true;
        $replyRight = self::replyRight($connection);
        $canReply = $replyRight ?? true;

        if ($connectionId === '' || $accountUserId === 0) {
            return 'ignored';
        }
        if ($replyRight === null && $isEnabled) {
            Log::warning('telegram connection update says nothing about the reply right', [
                'metric' => 'telegram.connection.no_reply_right',
                'bot_id' => $botId,
                'connection_id' => $connectionId,
            ]);
        }

        $accountName = $this->accountName($user);
        $accountUsername = is_string($user['username'] ?? null) ? $user['username'] : null;
        $rights = is_array($connection['rights'] ?? null) ? $connection['rights'] : [];

        return DB::transaction(function () use ($botId, $connectionId, $accountUserId, $accountName, $accountUsername, $rights, $isEnabled, $canReply, $receivedAt): string {
            $existing = DB::table('telegram_business_connections')
                ->where('bot_id', $botId)
                ->where('connection_id', $connectionId)
                ->lockForUpdate()
                ->first();

            if ($existing !== null && $this->isOlder($receivedAt, $existing->update_received_at)) {
                Log::info('telegram connection update skipped: a newer one was already applied', [
                    'metric' => 'telegram.connection.stale_update',
                    'bot_id' => $botId,
                    'connection_id' => $connectionId,
                ]);

                return is_string($existing->state) ? $existing->state : 'ignored';
            }

            // EC-11: the target state, derived purely from the update.
            // A connection that was EVER confirmed resumes to active on
            // can_reply=true — never back to pending. `paused` alone does not
            // prove it: EC-03 saves a first read-only grant as paused, and that
            // one still has to pass the confirm gate (SEC-04).
            $everConfirmed = $existing !== null
                && ($existing->state === 'active' || ($existing->state === 'paused' && $existing->confirmed_at !== null));
            $targetState = ! $isEnabled
                ? 'revoked'
                : (! $canReply ? 'paused' : ($everConfirmed ? 'active' : 'pending'));

            if ($existing === null) {
                DB::table('telegram_business_connections')->insert([
                    'id' => (string) Str::uuid7(),
                    'tenant_id' => $this->context->tenantId(),
                    'bot_id' => $botId,
                    'connection_id' => $connectionId,
                    'account_user_id' => $accountUserId,
                    'account_name' => $accountName,
                    'account_username' => $accountUsername, // SEC-04: the admin checks it against the phone
                    'user_chat_id' => $accountUserId,
                    'state' => $targetState,
                    'can_reply' => $canReply,
                    'rights' => json_encode($rights),
                    'update_received_at' => $receivedAt,
                ]);
                $priorState = null;
            } else {
                DB::table('telegram_business_connections')
                    ->where('id', $existing->id)
                    ->update([
                        'account_name' => $accountName, // EC-05 forward-rename
                        'account_username' => $accountUsername,
                        'can_reply' => $canReply,
                        'rights' => json_encode($rights),
                        'state' => $targetState,
                        'update_received_at' => $receivedAt ?? $existing->update_received_at,
                        'updated_at' => DB::raw('clock_timestamp()'),
                    ]);
                $priorState = $existing->state;
            }

            // EC-11 idempotence: no transition, no event.
            if ($priorState === $targetState) {
                return $targetState;
            }

            $this->onTransition($botId, $connectionId, $accountUserId, $targetState);

            return $targetState;
        });
    }

    /**
     * EC-03. Telegram has two forms of this right: the field `can_reply`, deprecated since Bot API 9.0, and the list
     * `rights`, which holds only what is granted. Where both are there, the narrower one counts. Null: neither is.
     *
     * @param  array<string, mixed>  $connection
     */
    private static function replyRight(array $connection): ?bool
    {
        $field = $connection['can_reply'] ?? null;
        $rights = $connection['rights'] ?? null;
        if (is_array($rights)) {
            return ($rights['can_reply'] ?? false) === true && ($field ?? true) === true;
        }

        return $field === null ? null : $field === true;
    }

    /** Two readings of the database clock; Postgres compares them, so their text form does not matter. */
    private function isOlder(?string $receivedAt, mixed $applied): bool
    {
        if ($receivedAt === null || ! is_string($applied)) {
            return false;
        }
        $row = DB::selectOne('SELECT ?::timestamptz < ?::timestamptz AS older', [$receivedAt, $applied]);

        return is_object($row) && ($row->older ?? false) === true;
    }

    /**
     * FR-07 step 3: the admin confirms "this is our account" — pending → active
     * (SEC-04). The row lock is EC-02: of two admins at once, one confirms and
     * the other is told it is already done.
     *
     * @return 'confirmed'|'already_active'|'not_pending'|'missing'
     */
    public function confirm(string $connectionId, string $adminId): string
    {
        return DB::transaction(function () use ($adminId, $connectionId): string {
            $row = DB::table('telegram_business_connections')->where('connection_id', $connectionId)->lockForUpdate()->first();
            if ($row === null) {
                return 'missing';
            }
            if ($row->state !== 'pending') {
                return $row->state === 'active' ? 'already_active' : 'not_pending';
            }

            DB::table('telegram_business_connections')->where('id', $row->id)->update([
                'state' => 'active',
                'confirmed_by' => $adminId,
                'confirmed_at' => DB::raw('clock_timestamp()'),
                'updated_at' => DB::raw('clock_timestamp()'),
            ]);
            $this->onTransition(is_scalar($row->bot_id) ? (string) $row->bot_id : '', $connectionId, is_numeric($row->account_user_id) ? (int) $row->account_user_id : 0, 'active');

            return 'confirmed';
        });
    }

    /**
     * EC-01: the admin rejects a wrong account — the connection row is deleted, the checklist
     * restarts. A stranger's read-only grant is saved as paused, and can be refused the same way.
     */
    public function reject(string $connectionId): bool
    {
        return DB::table('telegram_business_connections')
            ->where('connection_id', $connectionId)
            ->where(static fn (Builder $q): Builder => $q->where('state', 'pending')
                ->orWhere(static fn (Builder $paused): Builder => $paused->where('state', 'paused')->whereNull('confirmed_at')))
            ->delete() > 0;
    }

    /**
     * FR-04's acknowledged cascade: the bot is being archived, so its accounts go
     * too. Never-confirmed ones are dropped (EC-01); the rest are revoked with
     * everything FR-10 attaches to that. Runs inside the caller's transaction.
     */
    public function disconnectAll(string $botId): void
    {
        DB::table('telegram_business_connections')->where('bot_id', $botId)->where('state', 'pending')->delete();

        $live = DB::table('telegram_business_connections')
            ->where('bot_id', $botId)->whereIn('state', ['active', 'paused'])
            ->lockForUpdate()->get(['id', 'connection_id', 'account_user_id']);

        foreach ($live as $row) {
            DB::table('telegram_business_connections')->where('id', $row->id)->update([
                'state' => 'revoked',
                'updated_at' => DB::raw('clock_timestamp()'),
            ]);
            $this->onTransition(
                $botId,
                is_scalar($row->connection_id) ? (string) $row->connection_id : '',
                is_numeric($row->account_user_id) ? (int) $row->account_user_id : 0,
                'revoked',
            );
        }
    }

    private function onTransition(string $botId, string $connectionId, int $accountUserId, string $state): void
    {
        if (in_array($state, ['active', 'paused', 'revoked'], true)) {
            $this->events->publish('telegram.connection.'.$state, [
                'tenant_id' => $this->context->tenantId(),
                'bot_id' => $botId,
                'connection_id' => $connectionId,
                'account_user_id' => $accountUserId,
            ]);
        }

        if ($state === 'revoked') {
            // FR-10: flag open tickets, freeze outbound, prepare rescue data.
            $this->unreachable->onRevoked($botId, $connectionId);
        }

        if ($state === 'active') {
            // The same connection works again: its tickets can be answered.
            $this->unreachable->clear($connectionId);
        }

        // Notify on paused|revoked (FR-09) — unless FS-04 damping folds it.
        if (in_array($state, ['paused', 'revoked'], true)) {
            $this->notifyOrDigest($connectionId, $state);
        }
    }

    /** FS-04: >3 transitions/hour → one digest; the state was already applied truthfully. */
    private function notifyOrDigest(string $connectionId, string $state): void
    {
        $key = sprintf('t:%s:tg-flap:%s', $this->context->tenantId(), $connectionId);
        $connection = $this->redis->connection('volatile');
        $count = $connection->command('incr', [$key]);
        if ($count === 1) {
            $connection->command('expire', [$key, self::FLAP_WINDOW_SECONDS]);
        }

        $damped = is_numeric($count) && (int) $count > self::FLAP_THRESHOLD;

        $this->events->publish('telegram.connection.notified', [
            'tenant_id' => $this->context->tenantId(),
            'connection_id' => $connectionId,
            'state' => $state,
            'delivery' => $damped ? 'digest' : 'immediate',
        ]);
    }

    /** @param array<string, mixed> $user */
    private function accountName(array $user): string
    {
        $name = trim(implode(' ', array_filter([
            is_string($user['first_name'] ?? null) ? $user['first_name'] : null,
            is_string($user['last_name'] ?? null) ? $user['last_name'] : null,
        ])));

        return $name !== '' ? $name : (is_string($user['username'] ?? null) ? $user['username'] : 'Account');
    }
}
