<?php

declare(strict_types=1);

namespace App\Domain\Org\Restructure;

use App\Domain\Routing\Pipeline\PositionInQueue;
use App\Domain\Routing\Waiting\WaitingSets;
use App\Domain\Tickets\Guards\Move;
use App\Domain\Tickets\Placement\PlaceInQueue;
use App\Domain\Tickets\Transfer\TransferTicket;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Audit\AuditActor;
use App\Support\Audit\AuditLogger;
use App\Support\Cache\TenantCache;
use App\Support\Rbac\CapabilityMapProvider;
use Illuminate\Support\Facades\DB;

/**
 * Doc 11 FR-18 / NFR-05 / SEC-04 / EC-06 — the CHUNKED MOVER behind both delete wizards.
 *
 * Moves the tickets one CHUNK at a time (CHUNK rows per pass, each its own transaction — intake
 * for sibling queues never pauses: no table lock, no long transaction), every ticket through a
 * Doc 06 door (PlaceInQueue for a queue-to-queue move; TransferTicket for a department move —
 * routing never writes a ticket row), and per chunk:
 *   SEC-04 — the operator admin's permissions are RE-RESOLVED live (Doc 03's job semantics; the
 *            resolution instant recorded); a chunk under lost rights STOPS the move, nothing done
 *            silently;
 *   EC-06 — the waiting-set mirror MIGRATES: a waiting ticket leaves the old ZSET and joins the
 *            target's with the engine's own score (the same PositionInQueue the pipeline uses);
 *   progress — `org.restructure.executed` audited per chunk (chunk / chunk_total) and the cached
 *            progress row updated for the wizard's per-chunk status (T-06's cache shape).
 */
final class ChunkedMover
{
    public const CHUNK = 500;

    public function __construct(
        private readonly PlaceInQueue $place,
        private readonly TransferTicket $transfer,
        private readonly WaitingSets $waiting,
        private readonly PositionInQueue $position,
        private readonly CapabilityMapProvider $maps,
        private readonly AuditLogger $audit,
        private readonly TenantCache $cache,
    ) {}

    /**
     * Move every ticket the query names into `$targetQueueId` (same or another department).
     *
     * @param  callable(int $chunk, int $total): void|null  $betweenChunks  the isolation drill's hook
     * @param  ?string  $rgReplacementQueueId  N-11 / FR-01: when the deleted structure holds the is_rg queue, the tickets that sit
     *                                         in it go to THIS queue (the wizard-validated replacement) and nowhere else
     * @param  ?string  $deletedDepartmentId  the delete-department wizard names its department: a ticket of it that lies in an
     *                                        is_rg queue of ANOTHER department keeps that queue and gets only the new department
     * @param  array<string, string>  $perQueue  the queues whose tickets go somewhere of their own (B5-J18); the others go to `$targetQueueId`
     * @return array{moved: int, chunks: int}
     */
    public function move(string $wizard, string $targetId, \Illuminate\Database\Query\Builder $tickets, string $targetQueueId, User $actor, string $requiredPermission, ?callable $betweenChunks = null, ?string $rgReplacementQueueId = null, ?string $deletedDepartmentId = null, array $perQueue = []): array
    {
        /** @var object{id: string, department_id: string}|null $target */
        $target = DB::table('queues')->where('id', $targetQueueId)->whereNull('deleted_at')->where('is_active', true)->first(['id', 'department_id']);
        if ($target === null) {
            throw new RestructureRefused('target_queue_invalid', 'the target queue must be live and active');
        }
        $ordinaryTarget = $target;
        /** @var object{id: string, department_id: string}|null $replacement */
        $replacement = $rgReplacementQueueId === null ? null : DB::table('queues')->where('id', $rgReplacementQueueId)->whereNull('deleted_at')->where('is_active', true)->first(['id', 'department_id']);
        if ($rgReplacementQueueId !== null && $replacement === null) {
            throw new RestructureRefused('target_queue_invalid', 'the replacement queue must be live and active');
        }
        $own = [];
        foreach ($perQueue as $fromQueueId => $toQueueId) {
            /** @var object{id: string, department_id: string}|null $to */
            $to = DB::table('queues')->where('id', $toQueueId)->whereNull('deleted_at')->where('is_active', true)->first(['id', 'department_id']);
            if ($to === null) {
                throw new RestructureRefused('target_queue_invalid', 'the target queue must be live and active');
            }
            $own[$fromQueueId] = $to;
        }
        $total = (clone $tickets)->count();
        $chunkTotal = max(1, (int) ceil($total / self::CHUNK));
        $moved = 0;
        $chunk = 0;
        while (true) {
            $chunk++;
            // SEC-04: live rights, per chunk.
            $map = $this->maps->mapFor($actor);
            /** @var object{t: string} $clock */
            $clock = DB::selectOne('SELECT clock_timestamp() AS t');
            if (! $map->allows($requiredPermission)) {
                $this->progress($wizard, $targetId, $chunk, $chunkTotal, $moved, 'stopped_permission_lost');
                throw new RestructureRefused('permission_lost', sprintf('%s no longer held at chunk %d — the move stopped', $requiredPermission, $chunk));
            }
            /** @var list<string> $ids */
            $ids = (clone $tickets)->orderBy('id')->limit(self::CHUNK)->pluck('id')->all();
            if ($ids === []) {
                $chunk--;   // nothing left: this pass is not a chunk

                break;
            }
            $movedInChunk = DB::transaction(function () use ($ids, $ordinaryTarget, $own, $replacement, $actor, $deletedDepartmentId): int {
                $n = 0;
                foreach ($ids as $id) {
                    $ticket = Ticket::query()->find($id);
                    if (! $ticket instanceof Ticket) {
                        continue;
                    }
                    $from = $ticket->getAttribute('queue_id');
                    $from = is_string($from) ? $from : null;
                    /** @var object{is_rg: bool, department_id: string}|null $fromQueue */
                    $fromQueue = $from === null ? null : DB::table('queues')->where('id', $from)->first(['is_rg', 'department_id']);
                    $inRgQueue = $fromQueue !== null && (bool) $fromQueue->is_rg;
                    if ($from !== null && $inRgQueue && $deletedDepartmentId !== null && $fromQueue->department_id !== $deletedDepartmentId) {
                        // N-11: the ticket lies in an is_rg queue that is NOT deleted — it keeps its queue and gets only the new department.
                        $hadHolder = $ticket->assignee_id !== null;
                        $kept = $this->transfer->transfer($ticket, $ordinaryTarget->department_id, $actor, $from, Move::Restructure);
                        if ($hadHolder) {
                            $this->waitAgain($from, $kept);   // Doc 06 FR-15 may have taken the holder away: then it waits again in ITS queue
                        }
                        $n++;

                        continue;
                    }
                    // N-11: a ticket that lies in the deleted is_rg queue goes to the replacement is_rg queue — the one system case the guard allows.
                    $special = $replacement !== null && $inRgQueue;
                    $target = $special ? $replacement : ($own[$from ?? ''] ?? $ordinaryTarget);
                    $move = $special ? Move::QueueReplacement : Move::Restructure;
                    // A ticket of ANOTHER department that lies in the deleted is_rg queue keeps its department: only its queue is replaced.
                    $takesDepartment = $deletedDepartmentId === null || $ticket->department_id === $deletedDepartmentId;
                    $fresh = $takesDepartment && $ticket->department_id !== $target->department_id
                        ? $this->transfer->transfer($ticket, $target->department_id, $actor, $target->id, $move)   // Doc 06 FR-22: department + queue in one act
                        : $this->place->place($ticket, $target->id, $actor, 'restructure', $move);
                    // EC-06: the mirror migrates with the row.
                    if ($from !== null) {
                        $this->waiting->remove($from, $id);
                    }
                    $this->waitAgain($target->id, $fresh);
                    $n++;
                }

                return $n;
            });
            $moved += $movedInChunk;
            $this->audit->record('org.restructure.executed', 'department', $target->department_id, AuditActor::Staff, [
                'wizard' => $wizard, 'target_id' => $targetId, 'chunk' => $chunk, 'chunk_total' => $chunkTotal, 'moved' => $movedInChunk, 'actor_permissions_resolved_at' => $clock->t,
            ], actorId: $actor->identifier());
            $this->progress($wizard, $targetId, $chunk, $chunkTotal, $moved, 'running');
            if ($betweenChunks !== null) {
                $betweenChunks($chunk, $chunkTotal);
            }
            if ($movedInChunk < self::CHUNK && (clone $tickets)->doesntExist()) {
                break;
            }
        }
        $this->progress($wizard, $targetId, $chunk, $chunkTotal, $moved, 'done');

        return ['moved' => $moved, 'chunks' => $chunk];
    }

    /** An open ticket nobody holds stands in the waiting set of its queue, at the place its own waiting time gives it (EC-06). */
    private function waitAgain(string $queueId, Ticket $fresh): void
    {
        if ($fresh->assignee_id !== null || ! in_array((string) $fresh->status, ReferenceInventory::OPEN_FAMILY, true)) {
            return;
        }
        $id = $fresh->identifier();
        $pos = $this->position->compute($queueId, ['id' => $id, 'priority' => (string) $fresh->priority, 'reopened_count' => (int) $fresh->reopened_count, 'customer_id' => $fresh->customer_id, 'queued_at' => $fresh->getAttribute('queued_at'), 'tags' => []]);
        $queuedAt = $fresh->getAttribute('queued_at');
        $this->waiting->add($queueId, $id, WaitingSets::score($pos['starved'], $pos['rule_score'], is_string($queuedAt) ? (int) strtotime($queuedAt) : time()));
    }

    /** The wizard's per-chunk status row (cached, TTL one hour; invalidated by the next write). */
    public function progress(string $wizard, string $targetId, int $chunk, int $chunkTotal, int $moved, string $state): void
    {
        $this->cache->put('restructure:'.$wizard.':'.$targetId, ['chunk' => $chunk, 'chunk_total' => $chunkTotal, 'moved' => $moved, 'state' => $state], 3600, 'org.restructure.executed');
    }

    /** @return array{chunk: int, chunk_total: int, moved: int, state: string}|null */
    public function readProgress(string $wizard, string $targetId): ?array
    {
        $row = $this->cache->get('restructure:'.$wizard.':'.$targetId);
        if (! is_array($row) || ! is_int($row['chunk'] ?? null) || ! is_int($row['chunk_total'] ?? null) || ! is_int($row['moved'] ?? null) || ! is_string($row['state'] ?? null)) {
            return null;
        }

        return ['chunk' => $row['chunk'], 'chunk_total' => $row['chunk_total'], 'moved' => $row['moved'], 'state' => $row['state']];
    }
}
