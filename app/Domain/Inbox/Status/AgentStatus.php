<?php

declare(strict_types=1);

namespace App\Domain\Inbox\Status;

use App\Models\User;
use App\Support\Events\EventPublisher;
use App\Support\Tenancy\TenantContext;
use DomainException;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * FR-28 (S07 step 12): Online / Away / Offline — the ROUTING truth, not
 * surveillance (BR-06: active-time metrics derive from activity events,
 * never from this state).
 *
 * HEARTBEAT PHYSICS: presence lives where presence belongs — a TTL'd key in
 * redis-volatile (C-07), refreshed by the client's heartbeat. "Heartbeat
 * loss > 90 s → system-away" is MATERIALIZED ON READ: any read that finds
 * an `online` row with a dead heartbeat key writes the away/heartbeat_lost
 * row and publishes the transition — no scheduler needed for correctness,
 * and Doc 11's rescue timers get real rows either way.
 *
 * Every transition publishes `agent.status_changed` (catalogued, v1)
 * through the OUTBOX (C-06); Doc 11 consumes routability, Doc 15 counts
 * transitions. A FORCED status stores the supervisor's id (attribution —
 * "set by Dawit") and the DOOR audits it.
 */
final class AgentStatus
{
    private const HEARTBEAT_TTL_SECONDS = 90;

    private const STATUSES = ['online', 'away', 'offline'];

    public function __construct(
        private readonly TenantContext $context,
        private readonly RedisFactory $redis,
        private readonly EventPublisher $events,
    ) {}

    private function heartbeatKey(string $userId): string
    {
        return sprintf('t:%s:agent_heartbeat:%s', $this->context->tenantId(), $userId);
    }

    public function heartbeat(User $user): void
    {
        $this->redis->connection('volatile')->command('setex', [
            $this->heartbeatKey($user->identifier()), self::HEARTBEAT_TTL_SECONDS, '1',
        ]);
    }

    /** The user's own transition (manual|auto_idle|logout reasons). */
    public function set(User $user, string $status, string $reason = 'manual'): void
    {
        if ($status === 'online') {
            $this->heartbeat($user); // going online IS a heartbeat; before the row, or who looks in between sees a silent browser
        }
        $this->write($user->identifier(), $status, $reason, null);
    }

    /** The supervisor door — attribution stored; the ROUTE audits. A browser that went silent is written down first. */
    public function force(User $supervisor, string $targetUserId, string $status): void
    {
        $this->current($targetUserId);
        $this->write($targetUserId, $status, 'forced', $supervisor->identifier());
    }

    /**
     * Effective status, with heartbeat-loss MATERIALIZED: an online row
     * whose heartbeat key expired becomes away/heartbeat_lost — written and
     * published, not just displayed.
     *
     * @return array{status: string, reason: string|null, since: string|null, set_by_user_id: string|null}
     */
    public function current(string $userId): array
    {
        /** @var object{status: string, reason: string|null, since: string|null, set_by_user_id: string|null}|null $row */
        $row = DB::table('agent_statuses')->where('user_id', $userId)->first(['status', 'reason', 'since', 'set_by_user_id']);

        if ($row === null) {
            return ['status' => 'offline', 'reason' => null, 'since' => null, 'set_by_user_id' => null];
        }

        if ($row->status === 'online') {
            if (! $this->browserIsThere($userId)) {
                $this->write($userId, 'away', 'heartbeat_lost', null, onlyOver: $row->since);

                return $this->current($userId);
            }
        }

        return ['status' => $row->status, 'reason' => $row->reason, 'since' => $row->since, 'set_by_user_id' => $row->set_by_user_id];
    }

    /**
     * current() for many people in two looks: Doc 15's live floor reads a whole company at once. Whoever went silent
     * is declared lost by current() itself, so there is still one place that writes it.
     *
     * @param  list<string>  $userIds
     * @return array<string, array{status: string, reason: string|null, since: string|null, set_by_user_id: string|null}> only people who have a status row
     */
    public function currentMany(array $userIds): array
    {
        /** @var list<object{user_id: string, status: string, reason: string|null, since: string|null, set_by_user_id: string|null}> $rows */
        $rows = DB::table('agent_statuses')->whereIn('user_id', $userIds)->get(['user_id', 'status', 'reason', 'since', 'set_by_user_id'])->all();
        $online = [];
        foreach ($rows as $row) {
            if ($row->status === 'online') {
                $online[] = $row->user_id;
            }
        }
        $alive = [];
        if ($online !== []) {
            /** @var list<mixed> $beats */
            $beats = (array) $this->redis->connection('volatile')->command('mget', [array_map($this->heartbeatKey(...), $online)]);
            foreach ($online as $i => $userId) {
                $alive[$userId] = is_string($beats[$i] ?? null);
            }
        }
        $out = [];
        foreach ($rows as $row) {
            $out[$row->user_id] = ($alive[$row->user_id] ?? true)
                ? ['status' => $row->status, 'reason' => $row->reason, 'since' => $row->since, 'set_by_user_id' => $row->set_by_user_id]
                : $this->current($row->user_id);
        }

        return $out;
    }

    /** The row as it is, for a step that runs after current(): nobody is declared lost here. */
    public function isOnline(string $userId): bool
    {
        return DB::table('agent_statuses')->where('user_id', $userId)->value('status') === 'online';
    }

    private function browserIsThere(string $userId): bool
    {
        /** @var int|string $alive */
        $alive = $this->redis->connection('volatile')->command('exists', [$this->heartbeatKey($userId)]);

        return (int) $alive !== 0;
    }

    /**
     * Did the browser go silent, and the agent chose no status since? Away by choice is not lost (FR-28).
     * Under a supervisor's Away or Offline the loss counts only while the browser is silent now.
     */
    public function isLost(string $userId): bool
    {
        [$since, $forced] = $this->loss($userId);

        return $since !== null && (! $forced || ! $this->browserIsThere($userId));
    }

    /**
     * Since when the loss counts, in epoch seconds of the database (C-11); null when there is none.
     * "Away" or "Offline" set by a supervisor overwrites the row, but not the loss: write() keeps it beside.
     */
    public function lostSince(string $userId): ?int
    {
        return $this->loss($userId)[0];
    }

    /**
     * The row is read once: a supervisor's status that comes between two looks would hide the loss.
     *
     * @return array{0: int|null, 1: bool} [since when the agent is lost, under a supervisor's Away or Offline]
     */
    private function loss(string $userId): array
    {
        /** @var object{status: string, reason: string|null, s: int|string, lost: int|string|null}|null $row */
        $row = DB::table('agent_statuses')->where('user_id', $userId)
            ->selectRaw('status, reason, EXTRACT(EPOCH FROM since)::bigint AS s, EXTRACT(EPOCH FROM lost_since)::bigint AS lost')->first();
        $forced = $row !== null && $row->status !== 'online' && $row->reason === 'forced';
        $since = match (true) {
            $forced => $row->lost,
            $row?->status === 'away' && $row->reason === 'heartbeat_lost' => $row->s,
            default => null,
        };

        return [is_numeric($since) ? (int) $since : null, $forced];
    }

    /** The same row: Online, or a status that this person chose. "Away" or "Offline" set by a supervisor brings nobody back. */
    public function isBack(string $userId): bool
    {
        return DB::table('agent_statuses')->where('user_id', $userId)
            ->whereRaw("(status = 'online' OR COALESCE(reason, '') NOT IN ('heartbeat_lost', 'forced'))")->exists();
    }

    /** @param  string|null  $onlyOver  the start of the Online that was looked at: a newer status is not written over */
    private function write(string $userId, string $status, string $reason, ?string $setByUserId, ?string $onlyOver = null): void
    {
        if (! in_array($status, self::STATUSES, true)) {
            throw new DomainException('unknown agent status');
        }

        DB::transaction(function () use ($userId, $status, $reason, $setByUserId, $onlyOver): void {
            if ($onlyOver !== null && ! DB::table('agent_statuses')->where('user_id', $userId)->where('status', 'online')->where('since', $onlyOver)->lockForUpdate()->exists()) {
                return;
            }
            DB::table('agent_statuses')->upsert(
                [[
                    'id' => (string) Str::uuid7(),
                    'tenant_id' => $this->context->tenantId(),
                    'user_id' => $userId,
                    'status' => $status,
                    'reason' => $reason,
                    'set_by_user_id' => $setByUserId,
                    'since' => DB::raw('clock_timestamp()'),
                    'updated_at' => DB::raw('clock_timestamp()'),
                ]],
                ['tenant_id', 'user_id'],
                [
                    'status', 'reason', 'set_by_user_id', 'since', 'updated_at',
                    // The loss that a supervisor's Away or Offline covers, also when it is set twice. Every other status ends it.
                    'lost_since' => DB::raw($reason !== 'forced' || $status === 'online' ? 'NULL' : <<<'SQL'
                        CASE WHEN agent_statuses.status = 'online' THEN NULL
                             WHEN agent_statuses.reason = 'heartbeat_lost' THEN agent_statuses.since
                             WHEN agent_statuses.reason = 'forced' THEN agent_statuses.lost_since END
                        SQL),
                ],
            );

            // C-06: the transition rides the outbox inside this transaction.
            $this->events->publish('agent.status_changed', [
                'tenant_id' => $this->context->tenantId(),
                'user_id' => $userId,
                'status' => $status,
                'reason' => $reason,
                'set_by_user_id' => $setByUserId,
            ]);
        });
    }
}
