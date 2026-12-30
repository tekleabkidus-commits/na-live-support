<?php

declare(strict_types=1);

namespace App\Domain\Customers\Rg;

use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Events\EventPublisher;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Symfony\Component\Uid\UuidV7;

/**
 * FR-14/FR-15's STORAGE half — the one writer of the RG flag ([D09] owns
 * detection; [D11] routing; this document owns storage and visibility only,
 * §3's explicit split).
 *
 * Every set and clear is an INSERT into rg_flag_history (insert-only BY
 * GRANT — AC-05's immutability is physics) plus the current-state columns on
 * customers. `rg_flag_set_at` is PINNED-PROVENANCE: a BYTE-COPY of the
 * owning history row's own DB-time created_at, read back via RETURNING —
 * never a fresh clock (sabotage amendment #16, control #2; switching this
 * to now() must turn RgStorageTest's byte-equality red).
 *
 * source=ai (FR-14): actor is NULL — the (source='ai') = (actor_id IS NULL)
 * CHECK is the schema's own enforcement — and the triggering-excerpt
 * reference is MANDATORY ("always with the triggering excerpt reference");
 * the producer is Doc 09's ([D09] — fixtures drive it here).
 *
 * Clearing requires the permission + a reason (FR-15; the DOOR maps
 * customers.rg_flag.set); history is retained forever. Clearing an unset
 * flag is a NO-CHANGE result the caller's door declares as an A-37 causal
 * noop — this service just says so honestly via its return.
 *
 * SEC-02: both directions audited with reasons (high-visibility; Doc 17).
 *
 * A flag belongs to the person, so carry() gives it to the profile the person's data goes to (merge,
 * unlink, undo of a merge). Only clear() takes it away, and then from every profile merged into this
 * one as well (ruling 2026-12-29, docs/ANSWERS-FROM-DOC-AUTHOR.md).
 */
final class RgFlagService
{
    /** A deadlock (40P01) is tried again; three times in all. */
    public const TRIES = 3;

    public function __construct(
        private readonly TenantContext $context,
        private readonly EventPublisher $events,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>|null  $excerptRef
     * @return string the history row id
     */
    public function set(string $customerId, string $reason, string $source, ?string $actorId, ?array $excerptRef = null): string
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('an RG flag set requires a reason (FR-14/SEC-02)');
        }
        if ($source === 'ai' && $excerptRef === null) {
            throw new InvalidArgumentException('an AI-set RG flag always carries its triggering excerpt reference (FR-14)');
        }
        if ($source === 'staff' && $actorId === null) {
            throw new InvalidArgumentException('a staff-set RG flag carries its actor (FR-14/SEC-02)');
        }

        return DB::transaction(function () use ($customerId, $reason, $source, $actorId, $excerptRef): string {
            $customerId = $this->lockLive($customerId)->id;

            $history = $this->appendHistory($customerId, 'set', $source, $actorId, $reason, $excerptRef);

            // The byte-copy discipline: the current-state stamp IS the
            // history row's own DB stamp.
            DB::table('customers')->where('id', $customerId)->update([
                'rg_flag' => true,
                'rg_flag_set_by' => $actorId,
                'rg_flag_set_at' => $history->created_at,
                'rg_flag_reason' => $reason,
            ]);

            $this->events->publish('customer.rg_flag.set', [
                'tenant_id' => $this->context->tenantId(),
                'customer_id' => $customerId,
                'history_id' => $history->id,
                'source' => $source,
            ]);

            $this->audit->record(
                'customer.rg_flag.set',
                'customer',
                $customerId,
                $source === 'ai' ? AuditActor::System : AuditActor::Staff,
                ['reason' => $reason, 'source' => $source]
                    + ($source === 'staff' && $excerptRef !== null ? ['carried' => $excerptRef] : []),
                actorId: $actorId,
            );

            return $history->id;
        }, self::TRIES);
    }

    /** @return string|null the history row id; null = no-change (flag was not set — the door's A-37 noop) */
    public function clear(string $customerId, string $reason, string $actorId): ?string
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('an RG flag clear requires a reason (FR-15)');
        }

        return DB::transaction(function () use ($customerId, $reason, $actorId): ?string {
            // The decision is about the person: it also covers the flags of the profiles merged into this
            // one, so none of them comes back when a merge is undone.
            [$live, $merged] = $this->lockPerson($customerId);
            if (! $live->rg_flag) {
                return null;
            }
            $customerId = $live->id;

            $historyId = $this->writeClear($customerId, $reason, $actorId);
            foreach ($merged as $profile) {
                $this->writeClear($profile, $reason, $actorId, ['via' => 'merge', 'from_customer_id' => $customerId, 'from_history_id' => $historyId]);
            }

            return $historyId;
        }, self::TRIES);
    }

    /** @param array<string, mixed>|null $carried */
    private function writeClear(string $customerId, string $reason, string $actorId, ?array $carried = null): string
    {
        $history = $this->appendHistory($customerId, 'cleared', 'staff', $actorId, $reason, $carried);

        DB::table('customers')->where('id', $customerId)->update([
            'rg_flag' => false,
            'rg_flag_set_by' => null,
            'rg_flag_set_at' => null,
            'rg_flag_reason' => null,
        ]);

        $this->events->publish('customer.rg_flag.cleared', [
            'tenant_id' => $this->context->tenantId(),
            'customer_id' => $customerId,
            'history_id' => $history->id,
        ]);

        $this->audit->record(
            'customer.rg_flag.cleared',
            'customer',
            $customerId,
            AuditActor::Staff,
            ['reason' => $reason] + ($carried !== null ? ['carried' => $carried] : []),
            actorId: $actorId,
        );

        return $history->id;
    }

    /**
     * Give $toId the flag $fromId has. It never clears, and a profile that is flagged already stays as it
     * is. The new history row keeps the original reason and names the original row; its author is the
     * person whose act moved the data.
     *
     * Call it inside the transaction that moves the data: both profiles stay locked until that commits.
     *
     * @return string|null the history row id; null = nothing to carry
     */
    public function carry(string $fromId, string $toId, string $actorId, string $via): ?string
    {
        $from = $this->lock($fromId);
        if (! $from->rg_flag || $this->lock($toId)->rg_flag) {
            return null;
        }

        /** @var object{id: string, reason: string}|null $origin */
        $origin = DB::table('rg_flag_history')->where('customer_id', $from->id)->where('action', 'set')
            ->orderByDesc('created_at')->orderByDesc('id')
            ->first(['id', 'reason']);

        return $this->set($toId, $origin->reason ?? $from->rg_flag_reason ?? $via, 'staff', $actorId, [
            'via' => $via,
            'from_customer_id' => $from->id,
            'from_history_id' => $origin?->id,
        ]);
    }

    /**
     * Merged away in the meantime (a page still open, a merge that just finished)? The person is the
     * survivor now, and only the survivor is locked. The way there is read without locks: who needs several
     * profiles (a merge, an undo, clear()) locks them by id, so holding the merged one while waiting for the
     * survivor could block both.
     *
     * While we wait for the lock, a merge or an undo can end. So the way is read again with the lock held,
     * from the profile that was asked for.
     *
     * Public for a caller that must know, before it writes, whose chat it has: whoever moves a chat to
     * another profile needs this lock too. Call it inside a transaction.
     *
     * @return object{id: string, rg_flag: bool, rg_flag_reason: ?string}
     */
    public function lockLive(string $customerId): object
    {
        $live = $this->liveId($customerId);
        do {
            $row = $this->lock($asked = $live);
        } while (($live = $this->liveId($customerId)) !== $asked);

        return $row;
    }

    /**
     * The survivor and the flagged profiles merged into it, locked in one step by id, like a merge and an
     * undo do it (ADR 0044). Read again with the locks held: a merge or an undo can have ended meanwhile.
     *
     * @return array{object{id: string, rg_flag: bool, rg_flag_reason: ?string}, list<string>}
     */
    private function lockPerson(string $customerId): array
    {
        $live = $this->liveId($customerId);
        do {
            [$asked, $merged] = [$live, $this->flaggedBelow($live)];
            DB::table('customers')->whereIn('id', [$asked, ...$merged])->orderBy('id')->lock('for no key update')->pluck('id');
        } while (($live = $this->liveId($customerId)) !== $asked || $this->flaggedBelow($live) !== $merged);

        return [$this->lock($live), $merged];
    }

    /** @return list<string> */
    private function flaggedBelow(string $customerId): array
    {
        /** @var list<object{id: string}> $rows */
        $rows = DB::select(
            'WITH RECURSIVE below AS (
                 SELECT id, rg_flag FROM customers WHERE merged_into_id = ?
                 UNION
                 SELECT c.id, c.rg_flag FROM customers c JOIN below b ON c.merged_into_id = b.id
             )
             SELECT id FROM below WHERE rg_flag ORDER BY id',
            [$customerId],
        );

        return array_column($rows, 'id');
    }

    private function liveId(string $customerId): string
    {
        $seen = [];
        while (! isset($seen[$customerId]) && is_string($next = DB::table('customers')->where('id', $customerId)->value('merged_into_id'))) {
            $seen[$customerId] = true;
            $customerId = $next;
        }

        return $customerId;
    }

    /**
     * NO KEY UPDATE, not UPDATE: a history row that is being written holds a key-share lock on its
     * customer, and the stronger lock would wait for it while it waits for us.
     *
     * @return object{id: string, rg_flag: bool, rg_flag_reason: ?string}
     */
    private function lock(string $customerId): object
    {
        /** @var object{id: string, rg_flag: bool, rg_flag_reason: ?string} $row */
        $row = DB::table('customers')->where('id', $customerId)->lock('for no key update')
            ->sole(['id', 'rg_flag', 'rg_flag_reason']);

        return $row;
    }

    /** @param array<string, mixed>|null $excerptRef
     * @return object{id: string, created_at: string} */
    private function appendHistory(string $customerId, string $action, string $source, ?string $actorId, string $reason, ?array $excerptRef): object
    {
        /** @var object{id: string, created_at: string}|null $row */
        $row = DB::selectOne(
            <<<'SQL'
            INSERT INTO rg_flag_history (id, tenant_id, customer_id, action, source, actor_id, reason, excerpt_ref)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            RETURNING id, created_at::text AS created_at
            SQL,
            [
                (string) new UuidV7,
                $this->context->tenantId(),
                $customerId,
                $action,
                $source,
                $actorId,
                $reason,
                $excerptRef === null ? null : json_encode($excerptRef),
            ],
        );

        if ($row === null) {
            throw new \RuntimeException('rg_flag_history insert returned nothing — investigate.');
        }

        return $row;
    }
}
