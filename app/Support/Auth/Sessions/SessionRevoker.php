<?php

declare(strict_types=1);

namespace App\Support\Auth\Sessions;

use App\Jobs\Realtime\CloseLiveConnections;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Realtime\LiveConnections;
use App\Support\Tenancy\RunsWithinTenant;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Revoking a session, all the way down to the socket (Doc 02 T-04, FR-12, AC-04).
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * T-04 SPELLS OUT THREE EFFECTS, AND ALL THREE MATTER SEPARATELY:
 *
 *   1. the session key is DELETED — the next HTTP request is unauthenticated;
 *   2. `session.revoked:{id}` is PUBLISHED — other nodes learn about it;
 *   3. that session's SOCKETS ARE CLOSED — within 2 s (AC-04).
 *
 * Only (1) is enough for HTTP. Without (3) a revoked agent keeps receiving live
 * conversation traffic over an already-open websocket for as long as they leave
 * the tab open: the door is locked while they are still inside. That is the
 * scenario US-03 describes — "I spot an unfamiliar login location and revoke that
 * session instantly" — and "instantly" is worth nothing if the attacker's socket
 * survives it.
 *
 * HOW THE SOCKET IS CLOSED. Reverb implements Pusher's
 * `/apps/{app}/users/{user}/terminate_connections`, so revocation calls it over
 * the private API rather than inventing a signalling channel. The call is made
 * for the USER, not the session: Reverb authenticates connections per user, and
 * a terminated user simply reconnects on their surviving sessions. Over-closing
 * a socket costs a reconnect; under-closing one leaves a revoked principal
 * streaming, so the asymmetry is deliberate.
 *
 * FAILURE POSTURE. If Reverb is unreachable the session is STILL revoked — the
 * HTTP half already happened, and refusing to revoke because a socket could not
 * be closed would be strictly worse. The failure is logged with a named metric
 * (NFR-04's fail-open-with-metric shape), tried again by the queue, and the page is
 * told to check its rights (LiveConnections); it is not swallowed.
 * ─────────────────────────────────────────────────────────────────────────────
 */
final class SessionRevoker
{
    use RunsWithinTenant;

    public function __construct(
        private readonly SessionRegistry $registry,
        private readonly RedisFactory $redis,
        private readonly AuditLogger $audit,
        private readonly LiveConnections $live,
        private readonly string $connection,
    ) {}

    /**
     * Revoke one session and close its owner's sockets.
     */
    public function revoke(
        string $tenantId,
        string $userId,
        string $sessionId,
        string $reason,
        ?string $actorId = null,
    ): void {
        // Storage first: after this line the session cannot authenticate an HTTP
        // request, whatever else fails below.
        $this->registry->forget($tenantId, $userId, $sessionId);

        $this->publish($tenantId, $sessionId);
        $this->closeSockets($tenantId, $userId);

        $this->withinTenant($tenantId, function () use ($tenantId, $userId, $sessionId, $reason, $actorId): void {
            $this->audit->record(
                actionKey: 'auth.session.revoked',
                entity: 'user',
                entityId: $userId,
                actorType: $actorId === null ? AuditActor::System : AuditActor::Staff,
                payload: [
                    'reason' => $reason,
                    // The session id is an opaque identifier, not a credential —
                    // the session it named no longer exists by the time this is
                    // written. It is what makes a revocation traceable to the row
                    // on the devices screen the operator clicked.
                    'session_id' => $sessionId,
                ],
                actorId: $actorId,
                tenantId: $tenantId,
            );
        });
    }

    /**
     * Revoke every session of a user except, optionally, the current one.
     *
     * @return list<string> the revoked session ids
     */
    public function revokeAllFor(
        string $tenantId,
        string $userId,
        string $reason,
        ?string $exceptSessionId = null,
        ?string $actorId = null,
    ): array {
        $revoked = [];

        // FR-12/FR-13: "signed out everywhere" must hold against the remember
        // cookie too — FIRST, and even when no live session is left to revoke
        // (a person with only a remember cookie is exactly this case).
        $this->endRememberMe($tenantId, $userId);

        foreach ($this->registry->liveSessionsFor($tenantId, $userId) as $sessionId) {
            if ($sessionId === $exceptSessionId) {
                continue;
            }

            $this->revoke($tenantId, $userId, $sessionId, $reason, $actorId);
            $revoked[] = $sessionId;
        }

        return $revoked;
    }

    /**
     * End "Remember me" for a person: the stored token changes, so every
     * remember cookie issued before this moment signs nobody in (FR-13 —
     * StaffUserProvider::retrieveByToken compares against the stored token).
     *
     * THE FAULT THIS REPAIRS: a forced sign-out deleted the sessions and left
     * the token alone, so the old cookie signed the person straight back in.
     *
     * ONE TOKEN PER PERSON, not per device: ending it ends it on every device,
     * the one that asked included — that device stays signed in on its live
     * session and is simply not remembered after it (owner ruling, accepted).
     *
     * NOT called by revoke() itself: the session cap evicts the oldest session
     * through revoke() during a sign-in, and rotating there would kill the
     * remember cookie that very sign-in is about to issue. Callers that mean
     * "this person's access ends" call it: revokeAllFor, and the devices
     * screen's single sign-out.
     *
     * A person with no token keeps none — nothing is invented.
     */
    public function endRememberMe(string $tenantId, string $userId): void
    {
        $this->withinTenant($tenantId, static function () use ($userId): void {
            DB::table('users')
                ->where('id', $userId)
                ->whereNotNull('remember_token')
                ->update(['remember_token' => Str::random(60)]);
        });
    }

    /**
     * Doc 01 EC-03 (the inherited task): a suspended tenant's live sessions die
     * now, not at their owners' next request.
     *
     * @return int how many sessions were revoked
     */
    public function revokeEntireTenant(string $tenantId, string $reason): int
    {
        $count = 0;

        foreach ($this->registry->allForTenant($tenantId) as $entry) {
            $this->revoke($tenantId, $entry['user_id'], $entry['session_id'], $reason);
            $count++;
        }

        return $count;
    }

    /**
     * T-04's publish. Other application nodes subscribe to learn that a session
     * died elsewhere; the payload is the session id and nothing else.
     */
    private function publish(string $tenantId, string $sessionId): void
    {
        $this->redis->connection($this->connection)->publish(
            sprintf('session.revoked:%s', $sessionId),
            (string) json_encode(['tenant_id' => $tenantId, 'revoked_at' => CarbonImmutable::now()->toIso8601String()]),
        );
    }

    /**
     * FR-12 / Doc 07 SEC-01: the owner's open connections end now. Their surviving
     * sessions simply connect again.
     *
     * FAIL-OPEN, NEVER SILENT (NFR-04): the session is already gone, and refusing to
     * finish because a socket would not close would leave the account MORE accessible.
     * So a failure is recorded and handed to the queue, which tries again; the page is
     * told to check its rights either way.
     */
    public function closeSockets(string $tenantId, string $userId): void
    {
        try {
            $this->withinTenant($tenantId, function () use ($tenantId, $userId): void {
                $this->live->sessionEnded($tenantId, $userId);
                $failed = $this->live->close([$userId]);
                if ($failed !== []) {
                    $this->live->recordFailure([$userId], 1, implode('; ', $failed), final: false);
                    dispatch(new CloseLiveConnections([$userId], attempt: 2));
                }
            });
        } catch (Throwable $e) {
            $this->live->recordFailure([$userId], 1, $e->getMessage(), final: true);
        }
    }
}
